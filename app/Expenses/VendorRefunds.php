<?php

namespace App\Expenses;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\LineInput;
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
 * Vendor refunds (the expenses plan's sections G and I): money a vendor paid
 * back, into a bank or card account. The expense form turned around: its lines
 * say which accounts go down, usually the ones the expense went to.
 *
 * A refund may name the expense it gives back: one of the same vendor's
 * expenses, not void, and dated on or before the refund. The refunds of one
 * expense that are not void never come to more than the expense. One that names none (a rebate) has no such limit.
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The locks, in the order every invoicing writer keeps: the vendor's
 *     contact row, the expense the refund names, then the ledger's writer
 *     lock. Nothing is read before them. Then the request key: a refund
 *     already recorded with it is returned.
 *  2. Every refusal at once, nothing written: no vendor, or one that does not
 *     exist (a retired vendor may still pay back); the expense named; the
 *     date, the money fields and the lines, as an expense's.
 *  3. The entry, the row, its lines and the history line (ExpenseWriter). A
 *     contact that was not a vendor becomes one.
 */
final class VendorRefunds
{
    public const SOURCE_TYPE = Expense::KIND_VENDOR_REFUND;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly ExpenseForms $forms,
        private readonly ExpenseWriter $writer,
        private readonly Receipts $receipts,
    ) {}

    /**
     * Record a refund, or return the one this form already recorded. $fields
     * are an expense's (Expenses::record(); 'account_id' is the account paid
     * into), with 'contact_id' required, and 'refunds_expense_id' => ?int.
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
        $expenseId = ExpenseForms::id($fields['refunds_expense_id'] ?? null);
        [$files, $refusedFiles] = $this->receipts->given($fields['receipts'] ?? null);

        try {
            return DB::transaction(function () use ($contactId, $expenseId, $fields, $requestKey, $date, $files, $refusedFiles): Expense {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $expense = $expenseId === null ? null : Expense::query()->whereKey($expenseId)->lockForUpdate()->first();
                $this->numbering->holdLedger();
                $existing = $this->writer->byRequestKey($requestKey, Expense::KIND_VENDOR_REFUND);

                if ($existing !== null) {
                    return $existing;
                }

                [$values, $rows] = self::values($fields);
                $refusals = [...$this->refusals($contactId, $contact, $expenseId, $expense, $date, $values, $rows), ...$refusedFiles];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->writer->write(Expense::KIND_VENDOR_REFUND, $contact, [
                    'expense_date' => $date, ...$values,
                    'refunds_expense_id' => $expense?->id,
                ], $rows, $files, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->writer->byRequestKey($requestKey, Expense::KIND_VENDOR_REFUND) ?? throw $collision;
        }
    }

    /**
     * What record() would do with this form now, writing nothing and locking nothing, as Expenses::preview() says it for
     * an expense: every refusal but the receipts', and the lines the entry would post when there is none.
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>, lines: list<LineInput>}
     */
    public function preview(array $fields): array
    {
        try {
            $date = SettlementForms::date($fields['expense_date'] ?? null, Clock::date());
            $refusals = [];
        } catch (Refused $refused) {
            $date = null;
            $refusals = $refused->refusals();
        }

        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $expenseId = ExpenseForms::id($fields['refunds_expense_id'] ?? null);
        [$values, $rows] = self::values($fields);
        array_push($refusals, ...$this->refusals(
            $contactId, $contactId === null ? null : Contact::query()->find($contactId),
            $expenseId, $expenseId === null ? null : Expense::query()->find($expenseId), $date, $values, $rows,
        ));

        return ['refusals' => $refusals, 'lines' => $refusals === [] ? ExpenseWriter::lines(Expense::KIND_VENDOR_REFUND, $contactId, $values['account_id'], $values['amount_minor'], $rows) : []];
    }

    /**
     * The form's money fields and its lines, read.
     *
     * @param  array<string, mixed>  $fields
     * @return array{0: array{account_id: int|null, amount_minor: int|null, method: string|null, reference: string|null, memo: string|null}, 1: list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>}
     */
    private static function values(array $fields): array
    {
        return [[
            'account_id' => SettlementForms::integer($fields['account_id'] ?? null),
            'amount_minor' => SettlementForms::integer($fields['amount_minor'] ?? null),
            'method' => SettlementForms::text($fields['method'] ?? null),
            'reference' => SettlementForms::text($fields['reference'] ?? null),
            'memo' => SettlementForms::text($fields['memo'] ?? null),
        ], ExpenseForms::rows($fields['lines'] ?? null)];
    }

    /**
     * Every refusal but the receipts', in the order of the class's step 2.
     *
     * @param  string|null  $date  null when what was given is not a date (preview() has said so)
     * @param  array{account_id: int|null, amount_minor: int|null, method: string|null, reference: string|null, memo: string|null}  $values
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $rows
     * @return list<Refusal>
     */
    private function refusals(?int $contactId, ?Contact $contact, ?int $expenseId, ?Expense $expense, ?string $date, array $values, array $rows): array
    {
        return [
            ...self::vendor($contactId, $contact),
            ...($expenseId === null ? [] : $this->link($expense, $contact, $values['amount_minor'], $date)),
            ...($date === null ? [] : $this->forms->dates($date, 'a refund')),
            ...$this->forms->money($values['amount_minor'], $values['account_id'], $values['method'], $values['reference'], $values['memo']),
            ...$this->forms->lines($rows, $values['amount_minor'], false, 'refund'),
        ];
    }

    /** What is left of an expense to refund, in cents: its amount less the refunds that name it and are not void. */
    public function leftToRefund(Expense $expense): int
    {
        $refunds = Expense::query()->where('refunds_expense_id', $expense->id)->orderBy('id')->get(['id', 'amount_minor']);
        $void = DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->whereIn('document_id', $refunds->modelKeys())->pluck('document_id')->all();

        return $expense->amount_minor - (int) $refunds->whereNotIn('id', $void)->sum('amount_minor');
    }

    /** @return list<Refusal> */
    private static function vendor(?int $contactId, ?Contact $contact): array
    {
        return match (true) {
            $contactId === null => [Refusal::of(Reasons::VENDOR_REQUIRED, 'Choose the vendor the refund came from.')],
            $contact === null => [Refusal::of(Reasons::UNKNOWN_CONTACT, 'The vendor chosen is not among the contacts.')],
            default => [],
        };
    }

    /**
     * The refusals of the expense a refund names.
     *
     * @return list<Refusal>
     */
    private function link(?Expense $expense, ?Contact $contact, ?int $amount, ?string $date): array
    {
        if ($expense === null) {
            return [Refusal::of(Reasons::REFUND_LINK_NOT_ALLOWED, 'The expense chosen does not exist.')];
        }

        $label = $expense->label();

        if ($expense->kind !== Expense::KIND_EXPENSE) {
            return [Refusal::of(Reasons::REFUND_LINK_NOT_ALLOWED, "{$label} is not an expense, so a refund can't give it back.")];
        }

        $refusals = [];

        if ($contact !== null && $expense->contact_id !== $contact->id) {
            $refusals[] = Refusal::of(Reasons::REFUND_LINK_NOT_ALLOWED, "{$label} is not one of {$contact->name}'s expenses.");
        }

        $void = DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->where('document_id', $expense->id)->first();

        if ($void !== null) {
            $refusals[] = Refusal::of(Reasons::REFUND_LINK_NOT_ALLOWED, sprintf('%s was voided on %s, so nothing of it is left to refund.', $label, Dates::words(Dates::plain((string) $void->void_date))));
        }

        // The date and how much is left are said only of an expense the refund may name.
        $mayName = $refusals === [];
        $paidOn = Dates::plain((string) $expense->expense_date);

        if ($mayName && $date !== null && $date < $paidOn) {
            $refusals[] = Refusal::of(Reasons::REFUND_BEFORE_EXPENSE, sprintf('%s is dated %s, so a refund of it can\'t be dated %s. Date it on or after that.', $label, Dates::words($paidOn), Dates::words($date)));
        }

        if ($mayName && $amount !== null && $amount > ($left = $this->leftToRefund($expense))) {
            $refunded = $expense->amount_minor - $left;
            $refusals[] = Refusal::of(Reasons::REFUND_OVER_EXPENSE, sprintf(
                '%s is %s%s. A refund of it can be at most %s; %s is %s more.',
                $label,
                $expense->amount()->format(),
                $refunded === 0 ? '' : ', and '.Money::ofMinor($refunded)->format().' of it is refunded already',
                Money::ofMinor($left)->format(),
                Money::ofMinor($amount)->format(),
                Money::ofMinor($amount - $left)->format(),
            ));
        }

        return $refusals;
    }
}
