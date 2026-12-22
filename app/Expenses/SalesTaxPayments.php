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
use App\Models\Expense;
use App\Models\LedgerAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Sales tax payments (the expenses plan's sections F and I): money paid to a
 * tax agency, a vendor, for the dates the payment covers. It records money
 * paid; it is not a return.
 *
 * It has two parts, either of which may be left out, but not both. The tax
 * collected, paid over, lowers the account with the sales tax payable role,
 * and is at most what that account holds on the payment's date. The other
 * lines are an expense's lines, with an expense's rules: tax owed on sales
 * where none was collected, a penalty, interest. The total is worked out from
 * the two; the form does not give it. The tax paid over is kept as the first
 * of the payment's lines.
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The locks, as an expense's: the agency's contact row, then the ledger's
 *     writer lock. Nothing is read before them. Then the request key: a
 *     payment already recorded with it is returned.
 *  2. Every refusal at once, nothing written. The balance of sales tax payable
 *     is read here, holding the ledger, so no invoice can move it before the
 *     payment is posted.
 *  3. The entry, the row, its lines and the history line (ExpenseWriter). A
 *     contact that was not a vendor becomes one.
 */
final class SalesTaxPayments
{
    public const SOURCE_TYPE = Expense::KIND_SALES_TAX_PAYMENT;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly ExpenseForms $forms,
        private readonly ExpenseWriter $writer,
        private readonly Receipts $receipts,
    ) {}

    /**
     * Record a payment, or return the one this form already recorded. $fields:
     * ['expense_date' => ?'YYYY-MM-DD' (today when left out), 'contact_id' =>
     * int (the agency), 'account_id' => int (paid from), 'method' => ?one of
     * Expense::METHODS, 'reference' => ?string, 'memo' => ?string, 'tax_from'
     * and 'tax_to' => 'YYYY-MM-DD' (the first and last day it covers),
     * 'tax_paid_over_minor' => ?int, 'lines' => the other lines, as
     * Expenses::record()'s, 'receipts' => as Expenses::record()'s].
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
        [$files, $refusedFiles] = $this->receipts->given($fields['receipts'] ?? null);

        try {
            return DB::transaction(function () use ($contactId, $fields, $requestKey, $date, $files, $refusedFiles): Expense {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $this->numbering->holdLedger();
                $existing = $this->writer->byRequestKey($requestKey, Expense::KIND_SALES_TAX_PAYMENT);

                if ($existing !== null) {
                    return $existing;
                }

                [$values, $paidOver, $others] = self::values($fields);
                $payable = self::payable();
                $refusals = [...$this->refusals($contactId, $contact, $date, $values, $paidOver, $payable, $others), ...$refusedFiles];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                $rows = self::allRows($paidOver, $payable, $others);

                return $this->writer->write(Expense::KIND_SALES_TAX_PAYMENT, $contact, [
                    'expense_date' => $date, 'amount_minor' => array_sum(array_column($rows, 'amount_minor')), ...$values,
                ], $rows, $files, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->writer->byRequestKey($requestKey, Expense::KIND_SALES_TAX_PAYMENT) ?? throw $collision;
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
        [$values, $paidOver, $others] = self::values($fields);
        $payable = self::payable();
        array_push($refusals, ...$this->refusals($contactId, $contactId === null ? null : Contact::query()->find($contactId), $date, $values, $paidOver, $payable, $others));

        if ($refusals !== []) {
            return ['refusals' => $refusals, 'lines' => []];
        }

        $rows = self::allRows($paidOver, $payable, $others);

        return ['refusals' => [], 'lines' => ExpenseWriter::lines(Expense::KIND_SALES_TAX_PAYMENT, $contactId, $values['account_id'], array_sum(array_column($rows, 'amount_minor')), $rows)];
    }

    /** The account that holds the tax collected, or null when none has the role. */
    public static function payable(): ?LedgerAccount
    {
        return LedgerAccount::query()->where('role', 'sales_tax_payable')->first();
    }

    /** What that account holds at the end of a date, in cents: a plus is tax owed. The most of it a payment on the date can pay over. */
    public static function holds(LedgerAccount $payable, string $date): int
    {
        // The account's credit side is what is owed, so the sum is turned around.
        return Money::ofMinor((string) (DB::table('ledger_lines')->where('account_id', $payable->id)->where('entry_date', '<=', $date)->sum('amount_minor') ?: 0))->negated()->minor();
    }

    /**
     * The form's fields but its date and agency, read: those kept as they are, the tax paid over (0 when left out, null
     * when it can't be read), and the other lines.
     *
     * @param  array<string, mixed>  $fields
     * @return array{0: array{account_id: int|null, method: string|null, reference: string|null, memo: string|null, tax_from: string|null, tax_to: string|null}, 1: int|null, 2: list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>}
     */
    private static function values(array $fields): array
    {
        $given = $fields['tax_paid_over_minor'] ?? null;

        return [[
            'account_id' => SettlementForms::integer($fields['account_id'] ?? null),
            'method' => SettlementForms::text($fields['method'] ?? null),
            'reference' => SettlementForms::text($fields['reference'] ?? null),
            'memo' => SettlementForms::text($fields['memo'] ?? null),
            'tax_from' => SettlementForms::text($fields['tax_from'] ?? null),
            'tax_to' => SettlementForms::text($fields['tax_to'] ?? null),
        ], $given === null || $given === '' ? 0 : SettlementForms::integer($given), ExpenseForms::rows($fields['lines'] ?? null)];
    }

    /**
     * Every refusal but the receipts', in the order of the class's step 2.
     *
     * @param  string|null  $date  null when what was given is not a date (preview() has said so); what the account holds is then not asked
     * @param  array{account_id: int|null, method: string|null, reference: string|null, memo: string|null, tax_from: string|null, tax_to: string|null}  $values
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $others
     * @return list<Refusal>
     */
    private function refusals(?int $contactId, ?Contact $contact, ?string $date, array $values, ?int $paidOver, ?LedgerAccount $payable, array $others): array
    {
        return [
            ...self::agency($contactId, $contact),
            ...($date === null ? [] : $this->forms->dates($date, 'a sales tax payment')),
            ...self::period($values['tax_from'], $values['tax_to']),
            ...$this->forms->paidThrough($values['account_id'], $values['method']),
            ...$this->forms->referenceAndMemo($values['reference'], $values['memo']),
            ...self::paidOver($paidOver, $payable, $date),
            ...$this->parts($paidOver, $others),
        ];
    }

    /**
     * The payment's lines: the tax paid over first, when there is any, then the others.
     *
     * @param  list<array{account_id: int, amount_minor: int, memo: string|null}>  $others
     * @return list<array{account_id: int, amount_minor: int, memo: string|null}>
     */
    private static function allRows(int $paidOver, ?LedgerAccount $payable, array $others): array
    {
        return $paidOver === 0 ? $others : [['account_id' => $payable->id, 'amount_minor' => $paidOver, 'memo' => null], ...$others];
    }

    /** @return list<Refusal> */
    private static function agency(?int $contactId, ?Contact $contact): array
    {
        return match (true) {
            $contactId === null => [Refusal::of(Reasons::VENDOR_REQUIRED, 'Choose the tax agency the payment went to.')],
            $contact === null => [Refusal::of(Reasons::UNKNOWN_CONTACT, 'The tax agency chosen is not among the contacts.')],
            $contact->retired_at !== null => [Refusal::of(Reasons::VENDOR_RETIRED, "{$contact->name} is retired, so it takes no new payment. Restore it first, or choose another vendor.")],
            default => [],
        };
    }

    /** @return list<Refusal> the dates the payment covers: both given, and not turned around */
    private static function period(?string $from, ?string $to): array
    {
        return match (true) {
            $from === null || $to === null || ! Dates::isDate($from) || ! Dates::isDate($to) => [Refusal::of(Reasons::TAX_PERIOD_INVALID, 'Give the first and the last day the payment covers, as whole dates such as 2027-04-01.')],
            $to < $from => [Refusal::of(Reasons::TAX_PERIOD_INVALID, sprintf('The dates the payment covers end (%s) before they start (%s).', Dates::words($to), Dates::words($from)))],
            default => [],
        };
    }

    /**
     * The tax collected, paid over: an amount that can be read, not below
     * zero, and at most what sales tax payable holds on the payment's date.
     *
     * @return list<Refusal>
     */
    private static function paidOver(?int $paidOver, ?LedgerAccount $payable, ?string $date): array
    {
        if ($paidOver === null) {
            return [Refusal::of(Reasons::AMOUNT_INVALID, 'The tax collected, paid over, is not an amount that can be read.')];
        }

        if ($paidOver < 0) {
            return [Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO, 'The tax collected, paid over, can\'t be below zero.')];
        }

        if ($paidOver > ExpenseForms::AMOUNT_LIMIT) {
            return [Refusal::of(Reasons::AMOUNT_TOO_LARGE)];
        }

        if ($paidOver === 0) {
            return [];
        }

        if ($payable === null) {
            return [Refusal::of(Reasons::NO_SALES_TAX_ACCOUNT, 'No account holds the sales tax payable role, so there is no tax collected to pay over.')];
        }

        if ($date === null || $paidOver <= ($holds = self::holds($payable, $date))) {
            return [];
        }

        return [Refusal::of(Reasons::TAX_PAYMENT_OVER_PAYABLE, sprintf(
            '%s holds %s on %s; %s of this payment is more. Put it on a line below if it is tax you did not collect.',
            $payable->name,
            Money::ofMinor($holds)->format(),
            Dates::words($date),
            Money::ofMinor($paidOver - max(0, $holds))->format(),
        ))];
    }

    /**
     * The payment's parts together: one of them at least; the other lines, as
     * an expense's; and, once every amount can be read, a total above zero.
     *
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $others
     * @return list<Refusal>
     */
    private function parts(?int $paidOver, array $others): array
    {
        if ($others === []) {
            return $paidOver === 0 ? [Refusal::of(Reasons::NO_LINES, 'The payment has no tax paid over and no other line. Give one of them at least.')] : [];
        }

        if (count($others) + ($paidOver === 0 ? 0 : 1) > ExpenseForms::LINES_LIMIT) {
            return [Refusal::of(Reasons::TOO_MANY_LINES, 'A payment has at most '.ExpenseForms::LINES_LIMIT.' lines, the tax paid over included.')];
        }

        $refusals = $this->forms->lines($others, null, false, 'payment', true);
        $amounts = [$paidOver, ...array_column($others, 'amount_minor')];

        return in_array(null, $amounts, true) || $paidOver < 0 ? $refusals : [...$refusals, ...$this->forms->amount(array_sum($amounts))];
    }
}
