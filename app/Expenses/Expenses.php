<?php

namespace App\Expenses;

use Anvil\Core\Clock;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Expense;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Expenses (the expenses plan's sections B, C and I): money paid out of a bank
 * or card account, to one account or split over several. The same form pays
 * for the owner's draw, a loan's interest and principal, equipment, and a bill
 * that is on payables.
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The locks, in the order every invoicing writer keeps: the vendor's
 *     contact row, when the form names one, then the voided expense a copy
 *     names, then the ledger's writer lock. Nothing is read before them.
 *     Then the request key: an expense already recorded with it is returned,
 *     so the same form sent twice pays once.
 *  2. Every refusal at once, nothing written: the vendor (one that does not
 *     exist, or is retired); the expense a copy names; the date (closed books,
 *     before the books' start); the amount above zero; a bank or card account;
 *     the method; the reference and memo not too long; and the lines
 *     (ExpenseForms::lines()).
 *  3. The entry, the row, its lines and the history line (ExpenseWriter). A
 *     contact that was not a vendor becomes one.
 *
 * A copy ("Void and copy", ExpenseVoids) is an expense like any other, with an
 * id and an entry of its own, that names the voided expense it corrects. Only
 * a void expense can be named: while it stands, both would count.
 *
 * A vendor may be left out (a bank fee, the owner's draw), but not when a line
 * is on payables, which are kept by vendor. A vendor's default account is not
 * read here: it fills the form's first line (Vendors::startingAccount()).
 */
final class Expenses
{
    public const SOURCE_TYPE = Expense::KIND_EXPENSE;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly ExpenseForms $forms,
        private readonly ExpenseWriter $writer,
        private readonly Receipts $receipts,
    ) {}

    /**
     * Record an expense, or return the one this form already recorded.
     * $fields: ['expense_date' => ?'YYYY-MM-DD' (today when left out),
     * 'contact_id' => ?int, 'account_id' => int (paid from), 'amount_minor' =>
     * int, 'method' => ?one of Expense::METHODS, 'reference' => ?string,
     * 'memo' => ?string, 'lines' => [['account_id' => int, 'amount_minor' =>
     * int, 'memo' => ?string], ...], 'copied_from_expense_id' => ?int (the
     * voided expense this one corrects), 'receipts' => [['name' => string,
     * 'bytes' => string], ...] (files kept with it; one refused refuses the
     * whole form)].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): Expense
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($fields['expense_date'] ?? null, Clock::date());
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $copiedId = ExpenseForms::id($fields['copied_from_expense_id'] ?? null);
        [$files, $refusedFiles] = $this->receipts->given($fields['receipts'] ?? null);

        try {
            return DB::transaction(function () use ($contactId, $copiedId, $fields, $requestKey, $date, $files, $refusedFiles): Expense {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $copied = $copiedId === null ? null : Expense::query()->whereKey($copiedId)->lockForUpdate()->first();
                $this->numbering->holdLedger();
                $existing = $this->writer->byRequestKey($requestKey, Expense::KIND_EXPENSE);

                if ($existing !== null) {
                    return $existing;
                }

                $amount = SettlementForms::integer($fields['amount_minor'] ?? null);
                $accountId = SettlementForms::integer($fields['account_id'] ?? null);
                $method = SettlementForms::text($fields['method'] ?? null);
                $reference = SettlementForms::text($fields['reference'] ?? null);
                $memo = SettlementForms::text($fields['memo'] ?? null);
                $rows = ExpenseForms::rows($fields['lines'] ?? null);

                $refusals = [
                    ...self::vendor($contactId, $contact),
                    ...($copiedId === null ? [] : self::copied($copied)),
                    ...$this->forms->dates($date, 'an expense'),
                    ...$this->forms->money($amount, $accountId, $method, $reference, $memo),
                    ...$this->forms->lines($rows, $amount, $contactId === null, 'payment'),
                    ...$refusedFiles,
                ];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->writer->write(Expense::KIND_EXPENSE, $contact, [
                    'expense_date' => $date, 'account_id' => $accountId, 'amount_minor' => $amount, 'method' => $method, 'reference' => $reference, 'memo' => $memo,
                    ...($copied === null ? [] : ['copied_from_expense_id' => $copied->id]),
                ], $rows, $files, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->writer->byRequestKey($requestKey, Expense::KIND_EXPENSE) ?? throw $collision;
        }
    }

    /** @return list<Refusal> */
    private static function vendor(?int $contactId, ?Contact $contact): array
    {
        return match (true) {
            $contactId === null => [],
            $contact === null => [Refusal::of(Reasons::UNKNOWN_CONTACT, 'The vendor chosen is not among the contacts.')],
            $contact->retired_at !== null => [Refusal::of(Reasons::VENDOR_RETIRED, "{$contact->name} is retired, so it takes no new expense. Restore it first, or choose another vendor.")],
            default => [],
        };
    }

    /** @return list<Refusal> the expense a copy names: an expense, and void */
    private static function copied(?Expense $expense): array
    {
        return match (true) {
            $expense === null => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, 'The expense this is a copy of does not exist.')],
            $expense->kind !== Expense::KIND_EXPENSE => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, "{$expense->label()} is not an expense, so an expense can't be a copy of it.")],
            ! DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->where('document_id', $expense->id)->exists() => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, "{$expense->label()} is not void, so both would count. Void it first, then record the copy.")],
            default => [],
        };
    }
}
