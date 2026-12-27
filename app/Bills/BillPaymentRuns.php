<?php

namespace App\Bills;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Expenses\ExpenseAccounts;
use App\Expenses\ExpenseForms;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The payment run (the bills plan's section H): bills of several vendors
 * ticked on one page and paid from one account, on one day, by one method. It
 * records one payment for each vendor (BillPayments), with one check number
 * each when they are checks. The run itself is not kept: what it leaves is its
 * payments.
 *
 * A TICKED BILL IS PAID IN FULL: all it is owed on the run's day, less what is
 * applied to it later. No part of one is paid here, and no payment keeps a
 * rest; the payment's own form does both. The question page shows what each
 * bill is owed and sends it back, so what was agreed to is what is recorded: a
 * bill that is owed another amount by then is refused, not paid at the new one.
 *
 * THE ORDER is the vendors' names, compared without case, character by
 * character; of two with one name, the contact made first. Check numbers and
 * payments follow it.
 *
 * EACH PAYMENT IS ITS OWN TRANSACTION, all or nothing, one after another:
 *  1. The locks, as the payment's own: the vendor's contact row, its ticked
 *     bills in id order, the ledger's writer lock. Then the request key, made
 *     from the run's and the vendor (requestKey()): a payment recorded with it
 *     is the answer, whatever the form says now.
 *  2. Every refusal at once: a bill that would not be paid in full, and all
 *     that BillPayments refuses.
 *  3. The payment, as BillPayments records any.
 *
 * So a vendor that is refused leaves the others as they are, and so does a
 * failure between two of them. The same form sent again answers each vendor
 * paid already with its first payment, and records those that are not: nothing
 * is paid twice, and a run cut short is finished by sending it again. For this
 * record() is not called inside a transaction.
 */
final class BillPaymentRuns
{
    public function __construct(
        private readonly Numbering $numbering,
        private readonly Balances $balances,
        private readonly ExpenseForms $amounts,
        private readonly BillPayments $payments,
        private readonly BillSettlements $settlements,
        private readonly BillSettlementForms $forms,
        private readonly CheckNumbers $checks,
        private readonly Payables $payables,
    ) {}

    /** The request key of a vendor's payment in a run: 32 hex characters, the same for the same two. */
    public static function requestKey(string $runKey, int $contactId): string
    {
        return substr(hash('sha256', 'bill-run|'.RequestKeys::require($runKey)."|{$contactId}"), 0, 32);
    }

    /**
     * Every bill a run on a date may pay, for the form to list: by vendor in the run's order, each vendor's the oldest
     * due first (BillSettlements::openBills()). Each with the least it is owed on that date and every later one, which
     * is what the run pays, and its status on the date.
     *
     * @return list<array{bill: VendorBill, contact: Contact, owed: int, status: string, status_label: string}>
     */
    public function openBills(string $date): array
    {
        $owing = array_filter($this->payables->billsOn($date), static fn (array $row): bool => $row['owed_minor'] !== 0);
        $statuses = array_column($owing, null, 'bill_id');
        $rows = [];

        foreach (self::byName(Contact::query()->whereIn('id', array_unique(array_column($owing, 'contact_id')))->get()->all()) as $contact) {
            foreach ($this->settlements->openBills($contact->id, $date) as ['bill' => $bill, 'owed' => $owed]) {
                $rows[] = ['bill' => $bill, 'contact' => $contact, 'owed' => $owed, 'status' => $statuses[$bill->id]['status'], 'status_label' => $statuses[$bill->id]['status_label']];
            }
        }

        return $rows;
    }

    /**
     * The payments a run's form has recorded, by their number, void ones too: what its result page names when nothing
     * else is left of the run. None when the key is no run's.
     *
     * @return list<BillPayment>
     */
    public function recorded(string $runKey): array
    {
        $paid = [];

        foreach (BillPayment::query()->distinct()->orderBy('contact_id')->pluck('contact_id')->chunk(500) as $contacts) {
            $keys = $contacts->map(static fn (mixed $id): string => self::requestKey($runKey, (int) $id))->values()->all();
            array_push($paid, ...BillPayment::query()->with(['contact', 'account', 'entry', 'applications.bill'])->whereIn('request_key', $keys)->get()->all());
        }

        usort($paid, static fn (BillPayment $a, BillPayment $b): int => $a->id <=> $b->id);

        return $paid;
    }

    /**
     * What record() would do with this form now, for the question page: one payment for each vendor, in the run's
     * order. It writes nothing and locks nothing; record() checks again.
     *
     *  - refusals: what stops every payment: no bill ticked, one that does not exist, the date, the account, the
     *    method, the memo;
     *  - payments: for each vendor its bills with what each is paid, their sum, the check number suggested for it (null
     *    when the run writes no checks, when none was written from the account before, or when the payment is refused),
     *    the reference it would carry (the one typed, or else the one suggested), its own refusals and its notices;
     *  - total_minor: what would be paid, the refused left out;
     *  - balance_before_minor and balance_after_minor: what the account holds at the end of the run's day, in the
     *    ledger's sign, and that less the total; null when the date or the account is refused.
     *
     * @param  array<string, mixed>  $fields  as record() takes them; a bill's owed_minor and a vendor's reference may be left out
     * @return array{refusals: list<Refusal>, payments: list<array{contact: Contact, bills: list<array{bill: VendorBill, amount_minor: int}>, amount_minor: int, suggested_check: string|null, reference: string|null, refusals: list<Refusal>, notices: list<string>}>, total_minor: int, balance_before_minor: int|null, balance_after_minor: int|null}
     */
    public function preview(array $fields): array
    {
        $fields = self::dated($fields);
        ['vendors' => $vendors, 'refusals' => $unread] = self::ticked($fields);
        [$date, $refusedDate] = BillForms::date($fields['payment_date'], null);
        $accountId = SettlementForms::integer($fields['account_id'] ?? null);
        $method = SettlementForms::text($fields['method'] ?? null);
        $ofAll = [
            ...$refusedDate,
            ...$this->forms->dates($date, 'a payment', 'the payment'),
            ...$this->amounts->money(1, $accountId, (string) $method, null, SettlementForms::text($fields['memo'] ?? null)),
            ...BillPayments::payables(),
        ];
        $next = $accountId !== null && CheckNumbers::isCheck($method) ? $this->checks->suggest($accountId) : null;
        $payments = [];
        $total = 0;

        foreach ($vendors as ['contact' => $contact, 'rows' => $rows]) {
            $asked = $this->ask($contact, $rows, $fields);
            // What is wrong with the whole run is said once.
            $own = array_values(array_filter($asked['refusals'], static fn (Refusal $refusal): bool => ! in_array($refusal, $ofAll, false)));
            $recorded = $asked['refusals'] === [];
            $suggested = $recorded ? $next : null;
            $typed = self::typed($fields, $contact->id);
            $reference = $typed === null ? $suggested : SettlementForms::text($typed);

            if ($recorded) {
                $next = $next === null ? null : CheckNumbers::after($next);
                $total += $asked['amount_minor'];
            }

            $payments[] = [
                'contact' => $contact,
                'bills' => $asked['bills'],
                'amount_minor' => $asked['amount_minor'],
                'suggested_check' => $suggested,
                'reference' => $reference,
                'refusals' => $own,
                'notices' => $recorded ? $this->notices($asked['notices'], $accountId, $method, $typed === null ? $reference : null, $reference, $payments) : [],
            ];
        }

        $before = $date === null || ! ExpenseAccounts::isMoney($accountId === null ? null : LedgerAccount::query()->find($accountId))
            ? null
            : (int) ($this->balances->asOf($date)[$accountId] ?? Money::ofMinor(0))->minor();

        return [
            'refusals' => [...$unread, ...$ofAll],
            'payments' => $payments,
            'total_minor' => $total,
            'balance_before_minor' => $before,
            'balance_after_minor' => $before === null ? null : $before - $total,
        ];
    }

    /**
     * Record the run: for each vendor, in the run's order, the payment it now has or why it was refused.
     * $fields: ['payment_date' => ?'YYYY-MM-DD' (today when left out),
     * 'account_id' => int (the bank or card account), 'method' => one of
     * Expense::METHODS, 'memo' => ?string (each payment's), 'bills' =>
     * [['vendor_bill_id' => int, 'owed_minor' => int (what the question page
     * said it is owed, which is what is paid)], ...], 'references' =>
     * [contact id => ?string (the check number, as typed)]].
     *
     * @param  array<string, mixed>  $fields
     * @return list<RunPayment>
     *
     * @throws Refused nothing was recorded for any vendor: no bill is ticked, or one does not exist
     */
    public function record(array $fields, string $runKey): array
    {
        RequestKeys::require($runKey);
        $fields = self::dated($fields);
        ['vendors' => $vendors, 'refusals' => $unread] = self::ticked($fields);

        if ($unread !== []) {
            throw new Refused($unread);
        }

        $done = [];

        foreach ($vendors as ['contact' => $contact, 'rows' => $rows]) {
            // What was not shown was not agreed to.
            $rows = array_map(static fn (array $row): array => ['owed_minor' => $row['owed_minor'] ?? 0] + $row, $rows);

            try {
                $done[] = new RunPayment($contact->id, $contact->name, $this->pay($contact, $rows, $fields, self::requestKey($runKey, $contact->id)));
            } catch (Refused $refused) {
                $done[] = new RunPayment($contact->id, $contact->name, null, $refused);
            }
        }

        return $done;
    }

    /**
     * One vendor's payment, in its own transaction (see the class).
     *
     * @param  list<array{vendor_bill_id: int, owed_minor: int|null}>  $rows
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused
     */
    private function pay(Contact $contact, array $rows, array $fields, string $requestKey): BillPayment
    {
        try {
            return DB::transaction(function () use ($contact, $rows, $fields, $requestKey): BillPayment {
                $contact = Contact::query()->whereKey($contact->id)->lockForUpdate()->firstOrFail();
                BillSettlementForms::bills(array_column($rows, 'vendor_bill_id'), true);
                $this->numbering->holdLedger();
                $existing = BillPayments::byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $asked = $this->ask($contact, $rows, $fields);

                if ($asked['refusals'] !== []) {
                    throw new Refused($asked['refusals']);
                }

                return $this->payments->record($asked['form'], $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return BillPayments::byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * One vendor's payment as BillPayments takes it, and all that is refused of it.
     *
     * @param  list<array{vendor_bill_id: int, owed_minor: int|null}>  $rows
     * @param  array<string, mixed>  $fields
     * @return array{form: array<string, mixed>, bills: list<array{bill: VendorBill, amount_minor: int}>, amount_minor: int, refusals: list<Refusal>, notices: list<string>}
     */
    private function ask(Contact $contact, array $rows, array $fields): array
    {
        [$date] = BillForms::date($fields['payment_date'], null);
        $bills = BillSettlementForms::bills(array_column($rows, 'vendor_bill_id'));
        $paid = [];
        $notInFull = [];

        foreach ($rows as $index => $row) {
            /** @var VendorBill $bill */
            $bill = $bills->get($row['vendor_bill_id']);
            $from = max($date ?? '', Dates::plain((string) $bill->bill_date));
            $owed = $this->settlements->lowestOwedFrom($bill, $from);
            $amount = $row['owed_minor'] ?? $owed;
            $paid[] = ['bill' => $bill, 'amount_minor' => $amount];

            // More than is owed is refused by the payment itself, and so is an amount below zero.
            if ($amount >= 0 && $amount < $owed) {
                $notInFull[] = Refusal::of(Reasons::RUN_PAYS_IN_FULL, sprintf(
                    '%s is owed %s on %s, and this run would pay %s of it. A run pays each bill in full: look at it again.',
                    $bill->label(), Money::ofMinor($owed)->format(), Dates::words($from), Money::ofMinor($amount)->format(),
                ), $index + 1);
            } elseif ($amount === 0) {
                // The payment's form leaves out a row of $0.00, so what is wrong with the bill is said here.
                $void = BillSettlementForms::billVoid($bill, $index + 1);
                array_push($notInFull, ...($void !== [] ? $void : [Refusal::of(Reasons::APPLICATION_OVER_OPEN_BALANCE, sprintf('%s is owed nothing on %s, so there is nothing to pay.', $bill->label(), Dates::words($from)), $index + 1)]));
            }
        }

        $sum = array_sum(array_column($paid, 'amount_minor'));
        $form = [
            'contact_id' => $contact->id,
            'payment_date' => $fields['payment_date'],
            'account_id' => $fields['account_id'] ?? null,
            'amount_minor' => $sum,
            'method' => $fields['method'] ?? null,
            'reference' => self::typed($fields, $contact->id),
            'memo' => $fields['memo'] ?? null,
            'applications' => array_map(static fn (array $of): array => ['vendor_bill_id' => $of['bill']->id, 'amount_minor' => $of['amount_minor']], $paid),
            'keep_credit' => false,
        ];
        $asked = $this->payments->preview($form);
        // With nothing to pay, the bills say why; that the payment is of $0.00 adds nothing.
        $refusals = array_values(array_filter($asked['refusals'], static fn (Refusal $refusal): bool => $sum !== 0 || $refusal->reason !== Reasons::AMOUNT_NOT_ABOVE_ZERO));

        return ['form' => $form, 'bills' => $paid, 'amount_minor' => $sum, 'refusals' => [...$refusals, ...$notInFull], 'notices' => $asked['notices']];
    }

    /**
     * A payment's own notices, and what is odd about its check's number: suggested, it was not known to the payment's
     * own question, so it is asked here; and another payment of the run may carry it.
     *
     * @param  list<string>  $own
     * @param  list<array{contact: Contact, reference: string|null, refusals: list<Refusal>}>  $before  the payments before it in the run
     * @return list<string>
     */
    private function notices(array $own, ?int $accountId, ?string $method, ?string $suggested, ?string $reference, array $before): array
    {
        if ($accountId === null || ! CheckNumbers::isCheck($method)) {
            return $own;
        }

        $twice = array_values(array_filter($before, static fn (array $of): bool => CheckNumbers::same($of['reference'], $reference)));

        return array_values(array_filter([
            ...$own,
            $this->checks->usedAlready($accountId, $suggested),
            $twice === [] ? null : "Check {$reference} is given to {$twice[0]['contact']->name} in this run too.",
        ]));
    }

    /**
     * The form with its day: today when it was left out, read once, so that a run over midnight has one day.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function dated(array $fields): array
    {
        return ['payment_date' => SettlementForms::text($fields['payment_date'] ?? null) ?? Clock::date()] + $fields;
    }

    /** The reference typed for a vendor, or null when the form has no field for it: one emptied by hand is "". @param array<string, mixed> $fields */
    private static function typed(array $fields, int $contactId): ?string
    {
        $references = $fields['references'] ?? null;

        return is_array($references) && array_key_exists($contactId, $references) ? (string) SettlementForms::text($references[$contactId]) : null;
    }

    /**
     * The bills ticked, by vendor in the run's order, each vendor's in the form's order; one ticked twice counts once.
     * Read plainly, before anything is locked: a bill's vendor never changes, and no bill is deleted.
     *
     * @param  array<string, mixed>  $fields
     * @return array{vendors: list<array{contact: Contact, rows: list<array{vendor_bill_id: int, owed_minor: int|null}>}>, refusals: list<Refusal>}
     */
    private static function ticked(array $fields): array
    {
        $given = is_array($fields['bills'] ?? null) ? array_values($fields['bills']) : [];
        $rows = [];
        $refusals = $given === [] ? [Refusal::of(Reasons::RUN_NEEDS_A_BILL)] : [];
        $ids = array_map(static fn (mixed $row): ?int => is_array($row) ? SettlementForms::integer($row['vendor_bill_id'] ?? null) : null, $given);
        $bills = BillSettlementForms::bills($ids);

        foreach ($ids as $index => $id) {
            $bill = $id === null ? null : $bills->get($id);

            if ($bill === null) {
                $refusals[] = Refusal::of(Reasons::BILL_OTHER_VENDOR, 'A bill chosen does not exist.', $index + 1);
            } else {
                $rows[$bill->contact_id][$bill->id] ??= ['vendor_bill_id' => $bill->id, 'owed_minor' => SettlementForms::integer($given[$index]['owed_minor'] ?? null)];
            }
        }

        return [
            'vendors' => array_map(static fn (Contact $contact): array => ['contact' => $contact, 'rows' => array_values($rows[$contact->id])], self::byName(Contact::query()->whereIn('id', array_keys($rows))->get()->all())),
            'refusals' => $refusals,
        ];
    }

    /**
     * The run's order: by name, whatever its case, then the one recorded first.
     *
     * @param  array<int, Contact>  $contacts
     * @return list<Contact>
     */
    private static function byName(array $contacts): array
    {
        usort($contacts, static fn (Contact $a, Contact $b): int => strcmp(mb_strtolower($a->name, 'UTF-8'), mb_strtolower($b->name, 'UTF-8')) ?: $a->id <=> $b->id);

        return $contacts;
    }
}
