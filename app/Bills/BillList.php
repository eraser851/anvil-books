<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Models\Contact;
use App\Models\VendorBill;
use App\Models\VendorBillLine;

/**
 * The bills list and its CSV (the bills plan's section G), as they stand on a
 * day, by any of the filters (BillFilter), the twin of
 * App\Expenses\ExpenseList.
 *
 * The list is newest first, PER_PAGE to a page; its totals are of every bill
 * the filter takes, not of the page. Each bill has its figures and one status
 * on the day (Payables). A bill dated later is listed too, with what is owed on
 * it on its own date, as an invoice dated ahead is among the invoices. A void
 * bill is left out; shown when asked for, it counts nothing.
 *
 * The CSV has one row for every line of every bill listed, oldest first; a
 * carried-in bill, which has no lines, has one row of its whole amount. A
 * bill's total and what is owed on it are on its first row only, so each
 * column adds up. A void bill, when shown, keeps its amounts there, with its
 * void's date beside them: leave out the rows with a void date to have the
 * list's total.
 */
final class BillList
{
    public const PER_PAGE = 50;

    public const CSV_HEADER = ['Bill', 'Vendor', 'Vendor\'s number', 'Bill date', 'Due date', 'Account code', 'Account name', 'Line amount', 'Line memo', 'Bill total', 'Owed', 'Status', 'Void date'];

    /** What the CSV has as the account of a carried-in bill, which has none. */
    public const CARRIED_IN = 'Carried in';

    public function __construct(private readonly Payables $payables) {}

    /** A page of the list on a day; one before the first or after the last is the first or the last. */
    public function read(BillFilter $filter, string $date, int $page = 1): BillListReport
    {
        $all = $this->matching($filter, $date);
        $listed = self::listed($filter, $all, $date);
        $standing = array_filter($listed, static fn (array $bill): bool => $bill['status'] !== Payables::STATUS_VOID);
        $lastPage = max(1, (int) ceil(count($listed) / self::PER_PAGE));
        $page = min(max(1, $page), $lastPage);

        return new BillListReport(
            $filter,
            $date,
            self::named(array_slice(array_reverse($listed), ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            count($listed),
            count(array_filter($all, static fn (array $bill): bool => $bill['status'] === Payables::STATUS_VOID)),
            array_sum(array_column($standing, 'total_minor')),
            array_sum(array_column($standing, 'owed_minor')),
            $page,
            $lastPage,
        );
    }

    /** One row per line. */
    public function csv(BillFilter $filter, string $date): string
    {
        $csv = new CsvWriter(self::CSV_HEADER);

        foreach (array_chunk(self::named(self::listed($filter, $this->matching($filter, $date), $date)), 500) as $bills) {
            $lines = VendorBillLine::query()->with('account')->whereIn('vendor_bill_id', array_column($bills, 'bill_id'))->orderBy('line_no')->get()->groupBy('vendor_bill_id');

            foreach ($bills as $bill) {
                $rows = $bill['carried_in']
                    ? [[null, self::CARRIED_IN, Money::ofMinor($bill['total_minor']), null]]
                    : ($lines[$bill['bill_id']] ?? collect())->map(static fn (VendorBillLine $line): array => [$line->account->code, $line->account->name, Money::ofMinor($line->amount_minor), $line->memo])->all();

                foreach (array_values($rows) as $index => $row) {
                    $csv->row([
                        $bill['label'], $bill['vendor'], $bill['number'], $bill['bill_date'], $bill['due_date'],
                        ...$row,
                        $index === 0 ? Money::ofMinor($bill['total_minor']) : null,
                        $index === 0 ? Money::ofMinor($bill['owed_minor']) : null,
                        $bill['status_label'], $bill['void_date'],
                    ]);
                }
            }
        }

        return $csv->contents();
    }

    /**
     * The bills of the filter's vendor and dates, whatever their status, oldest first.
     *
     * @return list<array{bill_id: int, label: string, number: string|null, carried_in: bool, contact_id: int, bill_date: string, due_date: string, total_minor: int, owed_minor: int, settled_minor: int, void_date: string|null, status: string, status_label: string, days_late: int, bucket: string}>
     */
    private function matching(BillFilter $filter, string $date): array
    {
        $bills = VendorBill::query();

        if ($filter->contactId !== null) {
            $bills->where('contact_id', $filter->contactId);
        }

        if ($filter->from !== null) {
            $bills->where('bill_date', '>=', $filter->from);
        }

        if ($filter->to !== null) {
            $bills->where('bill_date', '<=', $filter->to);
        }

        $rows = $this->payables->read($bills->orderBy('id')->get()->all(), $date);
        usort($rows, static fn (array $a, array $b): int => [$a['bill_date'], $a['bill_id']] <=> [$b['bill_date'], $b['bill_id']]);

        return $rows;
    }

    /**
     * @template T of array{status: string, bill_date: string, due_date: string, owed_minor: int, ...}
     *
     * @param  list<T>  $bills
     * @return list<T>
     */
    private static function listed(BillFilter $filter, array $bills, string $date): array
    {
        return array_values(array_filter($bills, static fn (array $bill): bool => $filter->takes($bill, $date)));
    }

    /**
     * @param  list<array<string, mixed>>  $bills
     * @return list<array<string, mixed>> each with its vendor's name
     */
    private static function named(array $bills): array
    {
        $names = [];

        foreach (array_chunk(array_values(array_unique(array_column($bills, 'contact_id'))), 500) as $ids) {
            $names += Contact::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
        }

        return array_map(static fn (array $bill): array => $bill + ['vendor' => (string) $names[$bill['contact_id']]], $bills);
    }
}
