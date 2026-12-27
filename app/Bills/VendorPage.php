<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Expenses\VendorReading;
use App\Ledger\Dates;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Database\Eloquent\Builder;

/**
 * The figures behind a vendor's page once bills are kept (the bills plan's
 * section G), on a day, the twin of App\Invoicing\CustomerPage: what
 * App\Expenses\VendorReading gives (what it was paid this year and last,
 * payables in the ledger, its totals by account between two dates), and
 *
 *  - owed: its open bills on the day, not less what it holds; the total is
 *    owed less held, what you owe's row for it;
 *  - overdue: the part of it on bills past their due date, and how many;
 *  - held: the credits it holds, each with what is left of it, by date;
 *  - open_bills: the bills owed something, the earliest due first;
 *  - bills: its bills dated between the dates, and any other still owed
 *    something on the day, the newest first;
 *  - settlements: its payments of bills, its credits and what it paid back of
 *    them, dated between the dates, and any other with something left as
 *    credit on the day, the oldest first. What it paid back is a minus: it
 *    lowers what was paid;
 *  - expenses: its expenses, refunds and sales tax payments between the dates,
 *    as the expenses list has them;
 *  - documents: every document that names it between the dates, of every kind,
 *    in date order, void ones among them.
 *
 * A document's amount is its own, above zero, whichever way it counts: its
 * kind says which. On one day what is bought comes first, then credits, then
 * what was paid, then what was paid back, each as recorded.
 *
 * The totals by account are of the lines of its expenses and refunds and of
 * its bills and credits (BillCosts): what was bought in those dates, paid or
 * not. A payment of bills is in the documents and not in them.
 *
 * Queries: a fixed number, whatever it has.
 */
final class VendorPage
{
    /** The kinds of document in the order they are listed on one day: an expense and a tax payment are both bought and paid. */
    private const ORDER = [VendorBill::DOCUMENT_TYPE, 'expense', 'sales_tax_payment', VendorCredit::DOCUMENT_TYPE, BillPayment::DOCUMENT_TYPE, 'vendor_refund', VendorCreditRefund::DOCUMENT_TYPE];

    public function __construct(
        private readonly Payables $payables,
        private readonly BillSettlements $settlements,
        private readonly VendorReading $vendor,
    ) {}

    /** Whether anything of bills names a contact: it has a vendor's page then, also when it is no longer marked a vendor. */
    public static function names(int $contactId): bool
    {
        foreach ([VendorBill::class, VendorCredit::class, BillPayment::class] as $model) {
            if ($model::query()->where('contact_id', $contactId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{
     *     contact: Contact, from: string, to: string, on: string,
     *     owed_minor: int, overdue_minor: int, overdue_count: int, held_minor: int, total_minor: int,
     *     paid_this_year: Money, paid_last_year: Money, payables: Money,
     *     open_bills: list<array<string, mixed>>,
     *     held: list<array{type: string, id: int, label: string, date: string, left_minor: int}>,
     *     by_account: list<array{account: LedgerAccount, amount: Money}>, total: Money,
     *     documents: list<array{type: string, id: int, label: string, date: string, reference: string|null, amount_minor: int, status: string|null, void_date: string|null}>,
     *     bills: list<array<string, mixed>>,
     *     settlements: list<array{type: string, id: int, label: string, date: string, carried_in: bool, number: string|null, method: string|null, reference: string|null, account: LedgerAccount|null, amount_minor: int, left_minor: int|null, void_date: string|null}>,
     *     expenses: list<array<string, mixed>>,
     *     default_account: LedgerAccount|null,
     * } bills as open_bills, a void one's status void; settlements: account is null where no money moved, left_minor where nothing can be left; expenses as VendorReading::page()'s documents; open_bills as Payables::billsOn() gives them; reference is the vendor's own number or the method and number a document was paid by; status, a bill's on the day
     */
    public function on(Contact $vendor, string $from, string $to, string $date): array
    {
        $page = $this->vendor->page($vendor, $from, $to, $date);
        $open = array_values(array_filter($this->payables->billsOn($date, $vendor->id), static fn (array $bill): bool => $bill['owed_minor'] !== 0));
        $overdue = array_filter($open, static fn (array $bill): bool => $bill['days_late'] > 0);
        $held = $this->heldBy($vendor->id, $date);
        $range = static fn (string $model, string $column): Builder => $model::query()->where('contact_id', $vendor->id)->where($column, '>=', $from)->where($column, '<=', $to)->orderBy('id');
        $bills = $this->bills($range(VendorBill::class, 'bill_date')->get()->all(), $date);
        $credits = $range(VendorCredit::class, 'credit_date')->get()->all();
        $payments = array_values(array_filter($page['documents'], static fn (array $row): bool => BillMoney::isKind($row['kind'])));
        [$owedMinor, $heldMinor] = [array_sum(array_column($open, 'owed_minor')), array_sum(array_column($held, 'left_minor'))];

        return [
            'contact' => $vendor,
            'from' => $from,
            'to' => $to,
            'on' => $date,
            'owed_minor' => $owedMinor,
            'overdue_minor' => array_sum(array_column($overdue, 'owed_minor')),
            'overdue_count' => count($overdue),
            'held_minor' => $heldMinor,
            'total_minor' => $owedMinor - $heldMinor,
            'paid_this_year' => $page['paid_this_year'],
            'paid_last_year' => $page['paid_last_year'],
            'payables' => $page['payables'],
            'open_bills' => $open,
            'held' => $held,
            'by_account' => $page['by_account'],
            'total' => $page['total'],
            'documents' => self::documents($bills, $credits, $page['documents']),
            'bills' => self::newestFirst([...$bills, ...array_filter($open, static fn (array $bill): bool => ! in_array($bill['bill_id'], array_column($bills, 'bill_id'), true))]),
            'settlements' => self::settlements($credits, $payments, $held),
            'expenses' => array_values(array_filter($page['documents'], static fn (array $row): bool => ! BillMoney::isKind($row['kind']))),
            'default_account' => $page['default_account'],
        ];
    }

    /** @return list<array{type: string, id: int, label: string, date: string, left_minor: int}> */
    private function heldBy(int $contactId, string $date): array
    {
        $left = $this->settlements->leftOfEach($date, $contactId);
        $sources = BillSettlementForms::sources(array_map(static fn (array $of): array => ['line' => 1, 'vendor_bill_id' => null, 'from_type' => $of['type'], 'from_id' => $of['id'], 'amount_minor' => $of['left']], $left));
        $held = array_map(static function (array $of) use ($sources): array {
            $source = $sources["{$of['type']} {$of['id']}"];

            return ['type' => $of['type'], 'id' => $of['id'], 'label' => $source->label(), 'date' => BillSettlements::dateOf($source), 'left_minor' => $of['left']];
        }, $left);
        usort($held, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $held;
    }

    /**
     * Bills as Payables reads them on the day; a void is one whatever its date, as the rest of what is listed here.
     *
     * @param  list<VendorBill>  $bills
     * @return list<array<string, mixed>>
     */
    private function bills(array $bills, string $date): array
    {
        $voids = BillSettlements::voidDates(VendorBill::DOCUMENT_TYPE, array_column($bills, 'id'));

        return array_map(static function (array $bill) use ($voids): array {
            $void = $voids[$bill['bill_id']] ?? null;

            return $void === null ? $bill : ['status' => Payables::STATUS_VOID, 'status_label' => Payables::STATUS_LABELS[Payables::STATUS_VOID], 'owed_minor' => 0, 'void_date' => $void] + $bill;
        }, $this->payables->read($bills, $date));
    }

    /**
     * @param  list<array<string, mixed>>  $bills
     * @return list<array<string, mixed>>
     */
    private static function newestFirst(array $bills): array
    {
        usort($bills, static fn (array $a, array $b): int => [$b['bill_date'], $b['bill_id']] <=> [$a['bill_date'], $a['bill_id']]);

        return $bills;
    }

    /**
     * @param  list<VendorCredit>  $credits  dated between the dates
     * @param  list<array<string, mixed>>  $payments  payments of bills and refunds of credits between the dates, as the expenses list has them
     * @param  list<array{type: string, id: int, label: string, date: string, left_minor: int}>  $held  what is left on the day, dated whenever
     * @return list<array{type: string, id: int, label: string, date: string, carried_in: bool, number: string|null, method: string|null, reference: string|null, account: LedgerAccount|null, amount_minor: int, left_minor: int|null, void_date: string|null}>
     */
    private static function settlements(array $credits, array $payments, array $held): array
    {
        $left = [];

        foreach ($held as $of) {
            $left[$of['type'] === BillApplication::FROM_CREDIT ? VendorCredit::DOCUMENT_TYPE : BillPayment::DOCUMENT_TYPE][$of['id']] = $of['left_minor'];
        }

        // What still has something left is listed too, whenever it is dated.
        $creditIds = array_diff(array_keys($left[VendorCredit::DOCUMENT_TYPE] ?? []), array_column($credits, 'id'));
        $paymentIds = array_diff(array_keys($left[BillPayment::DOCUMENT_TYPE] ?? []), array_column(array_filter($payments, static fn (array $row): bool => $row['kind'] === BillPayment::DOCUMENT_TYPE), 'id'));
        $credits = [...$credits, ...($creditIds === [] ? [] : VendorCredit::query()->whereIn('id', $creditIds)->orderBy('id')->get()->all())];
        $payments = [...$payments, ...($paymentIds === [] ? [] : BillPayment::query()->with('account')->whereIn('id', $paymentIds)->orderBy('id')->get()->map(static fn (BillPayment $payment): array => [
            'kind' => BillPayment::DOCUMENT_TYPE, 'id' => $payment->id, 'label' => $payment->label(), 'date' => Dates::plain((string) $payment->payment_date), 'method' => $payment->method,
            'reference' => $payment->reference, 'money_account' => $payment->account, 'amount' => $payment->amount(), 'void_date' => null,
        ])->all())];
        $voids = BillSettlements::voidDates(VendorCredit::DOCUMENT_TYPE, array_column($credits, 'id'));
        $rows = [];

        foreach ($credits as $credit) {
            $rows[] = [
                'type' => VendorCredit::DOCUMENT_TYPE, 'id' => $credit->id, 'label' => $credit->label(), 'date' => Dates::plain((string) $credit->credit_date),
                'carried_in' => $credit->isCarriedIn(), 'number' => $credit->number, 'method' => null, 'reference' => null, 'account' => null,
                'amount_minor' => $credit->total_minor, 'left_minor' => $left[VendorCredit::DOCUMENT_TYPE][$credit->id] ?? 0, 'void_date' => $voids[$credit->id] ?? null,
            ];
        }

        foreach ($payments as $row) {
            $rows[] = [
                'type' => $row['kind'], 'id' => $row['id'], 'label' => $row['label'], 'date' => $row['date'],
                'carried_in' => false, 'number' => null, 'method' => $row['method'], 'reference' => $row['reference'], 'account' => $row['money_account'],
                'amount_minor' => $row['amount']->minor(), 'left_minor' => $row['kind'] === BillPayment::DOCUMENT_TYPE ? $left[BillPayment::DOCUMENT_TYPE][$row['id']] ?? 0 : null, 'void_date' => $row['void_date'],
            ];
        }

        return self::inOrder($rows);
    }

    /**
     * @param  list<array<string, mixed>>  $bills  as bills() gives them
     * @param  list<VendorCredit>  $credits
     * @param  list<array<string, mixed>>  $money  the rest, as VendorReading::page() gives them
     * @return list<array{type: string, id: int, label: string, date: string, reference: string|null, amount_minor: int, status: string|null, void_date: string|null}>
     */
    private static function documents(array $bills, array $credits, array $money): array
    {
        $documents = [];
        $voids = BillSettlements::voidDates(VendorCredit::DOCUMENT_TYPE, array_column($credits, 'id'));

        foreach ($bills as $bill) {
            $documents[] = ['type' => VendorBill::DOCUMENT_TYPE, 'id' => $bill['bill_id'], 'label' => $bill['label'], 'date' => $bill['bill_date'], 'reference' => $bill['number'], 'amount_minor' => $bill['total_minor'], 'status' => $bill['status'], 'void_date' => $bill['status'] === Payables::STATUS_VOID ? $bill['void_date'] : null];
        }

        foreach ($credits as $credit) {
            $documents[] = ['type' => VendorCredit::DOCUMENT_TYPE, 'id' => $credit->id, 'label' => $credit->label(), 'date' => Dates::plain((string) $credit->credit_date), 'reference' => $credit->number, 'amount_minor' => $credit->total_minor, 'status' => null, 'void_date' => $voids[$credit->id] ?? null];
        }

        foreach ($money as $row) {
            $documents[] = ['type' => $row['kind'], 'id' => $row['id'], 'label' => $row['label'], 'date' => $row['date'], 'reference' => trim("{$row['method']} {$row['reference']}") ?: null, 'amount_minor' => abs($row['amount']->minor()), 'status' => null, 'void_date' => $row['void_date']];
        }

        return self::inOrder($documents);
    }

    /**
     * By date, then by kind, then as recorded.
     *
     * @template T of array{type: string, id: int, date: string, ...}
     *
     * @param  list<T>  $rows
     * @return list<T>
     */
    private static function inOrder(array $rows): array
    {
        $order = array_flip(self::ORDER);
        usort($rows, static fn (array $a, array $b): int => [$a['date'], $order[$a['type']], $a['id']] <=> [$b['date'], $order[$b['type']], $b['id']]);

        return $rows;
    }
}
