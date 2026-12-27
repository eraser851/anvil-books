<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\VendorReading;
use App\Ledger\Dates;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;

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
        private readonly ExpenseList $money,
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
     * } open_bills as Payables::billsOn() gives them; reference is the vendor's own number or the method and number a document was paid by; status, a bill's on the day
     */
    public function on(Contact $vendor, string $from, string $to, string $date): array
    {
        $page = $this->vendor->page($vendor, $from, $to, $date);
        $open = array_values(array_filter($this->payables->billsOn($date, $vendor->id), static fn (array $bill): bool => $bill['owed_minor'] !== 0));
        $overdue = array_filter($open, static fn (array $bill): bool => $bill['days_late'] > 0);
        $held = $this->heldBy($vendor->id, $date);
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
            'documents' => $this->documents($vendor->id, $from, $to, $date),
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

    /** @return list<array{type: string, id: int, label: string, date: string, reference: string|null, amount_minor: int, status: string|null, void_date: string|null}> */
    private function documents(int $contactId, string $from, string $to, string $date): array
    {
        $documents = [];
        $bills = VendorBill::query()->where('contact_id', $contactId)->where('bill_date', '>=', $from)->where('bill_date', '<=', $to)->orderBy('id')->get();
        $credits = VendorCredit::query()->where('contact_id', $contactId)->where('credit_date', '>=', $from)->where('credit_date', '<=', $to)->orderBy('id')->get();
        // A void is shown whatever its date, as the rest of these are.
        $voids = [VendorBill::DOCUMENT_TYPE => BillSettlements::voidDates(VendorBill::DOCUMENT_TYPE, $bills->modelKeys()), VendorCredit::DOCUMENT_TYPE => BillSettlements::voidDates(VendorCredit::DOCUMENT_TYPE, $credits->modelKeys())];

        foreach ($this->payables->read($bills->all(), $date) as $bill) {
            $void = $voids[VendorBill::DOCUMENT_TYPE][$bill['bill_id']] ?? null;
            $documents[] = ['type' => VendorBill::DOCUMENT_TYPE, 'id' => $bill['bill_id'], 'label' => $bill['label'], 'date' => $bill['bill_date'], 'reference' => $bill['number'], 'amount_minor' => $bill['total_minor'], 'status' => $void === null ? $bill['status'] : Payables::STATUS_VOID, 'void_date' => $void];
        }

        foreach ($credits as $credit) {
            $documents[] = ['type' => VendorCredit::DOCUMENT_TYPE, 'id' => $credit->id, 'label' => $credit->label(), 'date' => Dates::plain((string) $credit->credit_date), 'reference' => $credit->number, 'amount_minor' => $credit->total_minor, 'status' => null, 'void_date' => $voids[VendorCredit::DOCUMENT_TYPE][$credit->id] ?? null];
        }

        foreach ($this->money->documents(new ExpenseFilter($from, $to, $contactId, showVoids: true)) as $row) {
            $documents[] = ['type' => $row['kind'], 'id' => $row['id'], 'label' => $row['label'], 'date' => $row['date'], 'reference' => trim("{$row['method']} {$row['reference']}") ?: null, 'amount_minor' => abs($row['amount']->minor()), 'status' => null, 'void_date' => $row['void_date']];
        }

        $order = array_flip(self::ORDER);
        usort($documents, static fn (array $a, array $b): int => [$a['date'], $order[$a['type']], $a['id']] <=> [$b['date'], $order[$b['type']], $b['id']]);

        return $documents;
    }
}
