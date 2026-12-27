<?php

namespace App\Bills;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Contacts\Contacts;
use App\Expenses\ExpenseForms;
use App\History\Action;
use App\History\History;
use App\Invoicing\DocumentIds;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Balances;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Paying bills (the bills plan's sections B and H): money paid to one vendor
 * from one bank or card account, over one of its bills or several, each in
 * whole or in part. What it is more than those is kept as a credit with the
 * vendor, when the form says so; with no bill at all it is then a payment in
 * advance. Books pays nobody: it records what was paid.
 *
 * One database transaction, all or nothing (the caller's when one is open,
 * which must have read nothing before):
 *  1. The locks, in the order every writer keeps: the vendor's contact row,
 *     the bills it pays in id order, the voided payment a copy names, then the
 *     ledger's writer lock. Nothing is read before them. Then the request key:
 *     a payment already recorded with it is returned, so the same form sent
 *     twice is one payment.
 *  2. Every refusal at once, nothing written: the vendor (none, or one that
 *     does not exist; a retired one may still be paid); the payment a copy
 *     names; the date (not a date, before the payables start date or none set,
 *     closed books, before the books' start); the amount above zero, a bank or
 *     card account, the method, the reference and memo not too long; an
 *     account with the payables role; each bill's rules
 *     (BillSettlementForms::onBills()); more on the bills than the payment is;
 *     and a rest that was not ticked to be kept.
 *  3. The entry, the row, one application for each bill in the form's order,
 *     and one history line. A contact that was not a vendor becomes one, with
 *     a history line of its own.
 *
 * The entry: the account it was paid from is line 1, down by the amount, and
 * payables line 2, up by it. The vendor is named on both.
 *
 * A copy ("Void and copy", BillVoids) is a payment like any other that names
 * the voided one it corrects; only a void one can be named, or both would
 * count.
 */
final class BillPayments
{
    public const SOURCE_TYPE = BillPayment::DOCUMENT_TYPE;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly Posting $posting,
        private readonly Contacts $contacts,
        private readonly ExpenseForms $amounts,
        private readonly BillSettlements $settlements,
        private readonly BillSettlementForms $forms,
        private readonly CheckNumbers $checks,
        private readonly Balances $balances,
    ) {}

    /**
     * The payment form's first proposal: the vendor's open bills on the date, oldest due first
     * (BillSettlements::openBills()), the amount filled into them in that order, each up to what it is owed, and what is
     * left over.
     *
     * @param  int|null  $first  the bill the form was opened for: filled before the others, in its own place among them
     * @return array{rows: list<array{bill: VendorBill, owed: int, amount_minor: int}>, left_over: int}
     */
    public function proposeFill(int $contactId, string $date, int $amount, ?int $first = null): array
    {
        $rows = [];
        $left = max(0, $amount);
        $open = $this->settlements->openBills($contactId, $date);
        $ofFirst = min($left, array_sum(array_map(static fn (array $row): int => $row['bill']->id === $first ? $row['owed'] : 0, $open)));
        $left -= $ofFirst;

        foreach ($open as ['bill' => $bill, 'owed' => $owed]) {
            if ($bill->id === $first) {
                $rows[] = ['bill' => $bill, 'owed' => $owed, 'amount_minor' => $ofFirst];

                continue;
            }

            $take = min($owed, $left);
            $left -= $take;
            $rows[] = ['bill' => $bill, 'owed' => $owed, 'amount_minor' => $take];
        }

        return ['rows' => $rows, 'left_over' => $left];
    }

    /**
     * Record a payment, or return the one this form already recorded.
     * $fields: ['contact_id' => int (the vendor), 'payment_date' =>
     * ?'YYYY-MM-DD' (today when left out), 'account_id' => int (the bank or
     * card account), 'amount_minor' => int, 'method' => one of
     * Expense::METHODS, 'reference' => ?string, 'memo' => ?string,
     * 'applications' => [['vendor_bill_id' => int, 'amount_minor' => int],
     * ...], 'keep_credit' => ?bool (the tick), 'copied_from_bill_payment_id'
     * => ?int (the voided payment this one corrects)].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): BillPayment
    {
        RequestKeys::require($requestKey);
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $copiedId = ExpenseForms::id($fields['copied_from_bill_payment_id'] ?? null);
        $rows = BillSettlementForms::rows($fields['applications'] ?? null);

        try {
            return DB::transaction(function () use ($contactId, $copiedId, $rows, $fields, $requestKey): BillPayment {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $bills = BillSettlementForms::bills(array_column($rows, 'vendor_bill_id'), true);
                $copied = $copiedId === null ? null : BillPayment::query()->whereKey($copiedId)->lockForUpdate()->first();
                $this->numbering->holdLedger();
                $existing = self::byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $read = $this->read($fields, $contactId, $contact, $rows, $bills, $copiedId, $copied);

                if ($read['refusals'] !== []) {
                    throw new Refused($read['refusals']);
                }

                /** @var Contact $contact */
                return $this->write($contact, $read, $rows, $copied, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return self::byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * What record() would do with this form now, writing nothing and locking nothing, for the question a form asks
     * before it records; record() checks again.
     *
     *  - refusals: every one record() would give;
     *  - lines: what its entry would post, the account it is paid from first; none when it is refused;
     *  - kept_minor: what is more than the bills it pays, ticked to be kept or not, also when the form is refused;
     *  - notices: what the person should know before saying yes, in sentences: a check number used on the account already
     *    is one, and stops nothing;
     *  - suggested_check: the number to propose for the check (CheckNumbers), also when the form is refused; null when the
     *    method is not check or no check from the account has one to go by;
     *  - balance_after_minor: what the account holds at the end of the payment's day with it recorded, in the ledger's
     *    sign; null when the form is refused.
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>, lines: list<LineInput>, kept_minor: int, notices: list<string>, suggested_check: string|null, balance_after_minor: int|null}
     */
    public function preview(array $fields): array
    {
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $copiedId = ExpenseForms::id($fields['copied_from_bill_payment_id'] ?? null);
        $rows = BillSettlementForms::rows($fields['applications'] ?? null);
        $contact = $contactId === null ? null : Contact::query()->find($contactId);
        $copied = $copiedId === null ? null : BillPayment::query()->find($copiedId);
        $read = $this->read($fields, $contactId, $contact, $rows, BillSettlementForms::bills(array_column($rows, 'vendor_bill_id')), $copiedId, $copied);
        $kept = max(0, (int) $read['values']['amount_minor'] - BillSettlementForms::sum($rows));
        $asked = $read['refusals'] === [];
        $checksOf = CheckNumbers::isCheck($read['values']['method']) ? $read['values']['account_id'] : null;

        return [
            'refusals' => $read['refusals'],
            'lines' => $asked ? self::lines((int) $read['payables'], (int) $contactId, (int) $read['values']['account_id'], (int) $read['values']['amount_minor']) : [],
            'kept_minor' => $kept,
            'notices' => ! $asked ? [] : array_values(array_filter([
                ...self::notices($contact, $kept, $copied),
                $checksOf === null ? null : $this->checks->usedAlready($checksOf, $read['values']['reference'], $copied?->id),
            ])),
            'suggested_check' => $checksOf === null ? null : $this->checks->suggest($checksOf),
            'balance_after_minor' => $asked ? (int) ($this->balances->asOf((string) $read['values']['payment_date'])[$read['values']['account_id']] ?? Money::ofMinor(0))->minor() - (int) $read['values']['amount_minor'] : null,
        ];
    }

    /**
     * The form read whole, with every refusal, in the order of the class's step 2.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     * @param  Collection<int, VendorBill>  $bills  the rows' bills, by id
     * @return array{values: array{payment_date: string|null, account_id: int|null, amount_minor: int|null, method: string|null, reference: string|null, memo: string|null}, payables: int|null, refusals: list<Refusal>}
     */
    private function read(array $fields, ?int $contactId, ?Contact $contact, array $rows, Collection $bills, ?int $copiedId, ?BillPayment $copied): array
    {
        [$date, $refusedDate] = BillForms::date($fields['payment_date'] ?? null, Clock::date());
        $values = [
            'payment_date' => $date,
            'account_id' => SettlementForms::integer($fields['account_id'] ?? null),
            'amount_minor' => SettlementForms::integer($fields['amount_minor'] ?? null),
            'method' => SettlementForms::text($fields['method'] ?? null),
            'reference' => SettlementForms::text($fields['reference'] ?? null),
            'memo' => SettlementForms::text($fields['memo'] ?? null),
        ];

        return [
            'values' => $values,
            'payables' => self::payablesId(),
            'refusals' => [
                ...BillForms::vendor($contactId, $contact, false),
                ...($copiedId === null ? [] : self::copied($copied)),
                ...$refusedDate,
                ...$this->forms->dates($date, 'a payment', 'the payment'),
                // A bill's payment always says how it was paid.
                ...$this->amounts->money($values['amount_minor'], $values['account_id'], (string) $values['method'], $values['reference'], $values['memo']),
                ...self::payables(),
                ...($contact === null || $date === null ? [] : $this->forms->onBills($contact->id, $date, $rows, $bills)),
                ...self::rest($values['amount_minor'], BillSettlementForms::sum($rows), filter_var($fields['keep_credit'] ?? false, FILTER_VALIDATE_BOOLEAN)),
            ],
        ];
    }

    private static function payablesId(): ?int
    {
        $id = LedgerAccount::query()->where('role', 'payables')->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return list<Refusal> an account holds what is owed; a payment run (BillPaymentRuns) says so once for all its payments */
    public static function payables(): array
    {
        return self::payablesId() === null ? [Refusal::of(Reasons::NO_PAYABLES_ACCOUNT, 'No account holds the payables role, so the payment has nowhere to take off what is owed.')] : [];
    }

    /** @return list<Refusal> the payment a copy names: one that is void */
    private static function copied(?BillPayment $payment): array
    {
        return match (true) {
            $payment === null => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, 'The payment this is a copy of does not exist.')],
            BillSettlements::voidDate(BillPayment::DOCUMENT_TYPE, $payment->id) === null => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, "{$payment->label()} is not void, so both would count. Void it first, then record the copy.")],
            default => [],
        };
    }

    /** @return list<Refusal> the bills come to the payment, or to less with the rest ticked to be kept */
    private static function rest(?int $amount, int $applied, bool $keep): array
    {
        if ($amount === null || $amount <= 0) {
            return [];
        }

        $words = static fn (int $minor): string => Money::ofMinor($minor)->format();

        return match (true) {
            $applied > $amount => [Refusal::of(Reasons::APPLICATIONS_OVER_PAYMENT, "The amounts on the bills add up to {$words($applied)}, {$words($applied - $amount)} more than the payment of {$words($amount)}.")],
            $applied === $amount || $keep => [],
            $applied === 0 => [Refusal::of(Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT, 'The payment names no bill. Say which bills it pays, or tick "Keep the rest as a credit with this vendor" to record it as paid in advance.')],
            default => [Refusal::of(Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT, "The payment is {$words($amount - $applied)} more than the bills it pays. Tick \"Keep the rest as a credit with this vendor\", or change the amounts.")],
        };
    }

    /** @return list<string> */
    private static function notices(?Contact $contact, int $kept, ?BillPayment $copied): array
    {
        return array_values(array_filter([
            $contact === null || $contact->is_vendor ? null : "{$contact->name} is marked a vendor when it is recorded.",
            $kept === 0 ? null : 'The rest, '.Money::ofMinor($kept)->format().", is kept as a credit with {$contact?->name}.",
            $copied === null ? null : "It is kept as the copy of {$copied->label()}, which is void.",
        ]));
    }

    /** The entry's lines (see the class): what write() posts, and what preview() shows. @return list<LineInput> */
    private static function lines(int $payables, int $contactId, int $accountId, int $amount): array
    {
        return [new LineInput($accountId, -$amount, $contactId), new LineInput($payables, $amount, $contactId)];
    }

    /** The payment a form already recorded, if any: a plain read, as BillForms::byRequestKey() is. */
    public static function byRequestKey(string $requestKey): ?BillPayment
    {
        return BillPayment::query()->where('request_key', $requestKey)->first();
    }

    /**
     * @param  array{values: array<string, mixed>, payables: int|null, refusals: list<Refusal>}  $read  with nothing refused
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     */
    private function write(Contact $contact, array $read, array $rows, ?BillPayment $copied, string $requestKey): BillPayment
    {
        $values = $read['values'];
        $batch = History::batch();

        if (! $contact->is_vendor) {
            $this->contacts->change($contact, ['is_vendor' => true], $batch);
        }

        $payment = new BillPayment($values + [
            'contact_id' => $contact->id,
            'copied_from_bill_payment_id' => $copied?->id,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole; its entry names the id, so it is chosen first, under the ledger's lock.
        $payment->id = DocumentIds::next(BillPayment::class);

        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $payment->id, 'paid'),
            $values['payment_date'],
            mb_substr("{$payment->label()} to {$contact->name}".ExpenseForms::methodAndReference($values['method'], $values['reference']), 0, 500),
            'bill_payment',
            self::lines((int) $read['payables'], $contact->id, $values['account_id'], $values['amount_minor']),
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for bill payment {$payment->id} was posted already.");
        }

        $payment->entry_id = $entry->id;
        $payment->save();

        $applications = [];

        foreach ($rows as $index => $row) {
            $applications[] = $this->settlements->apply((int) $row['vendor_bill_id'], BillApplication::FROM_PAYMENT, $payment->id, (int) $row['amount_minor'], $values['payment_date'], $requestKey, $index + 1);
        }

        History::record(Action::BILL_PAYMENT_RECORDED, Action::SUBJECT_BILL_PAYMENT, $payment->id, null, [
            'contact_id' => $contact->id,
            ...array_diff_key($values, ['memo' => true]),
            ...($copied === null ? [] : ['copied_from_bill_payment_id' => $copied->id]),
            'entry' => $entry->number,
            'applications' => array_map(static fn (BillApplication $of): array => ['application_id' => $of->id, 'vendor_bill_id' => $of->vendor_bill_id, 'amount_minor' => $of->amount_minor], $applications),
            'kept_as_credit_minor' => $values['amount_minor'] - BillSettlementForms::sum($rows),
        ], $batch);

        return $payment;
    }
}
