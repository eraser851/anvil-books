<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Support\Facades\DB;

/**
 * What the bills of a vendor put on each account, for the vendor's totals by
 * account (App\Expenses\VendorReading): the lines of its bills dated in some
 * days, less those of its credits, void ones left out whatever the date of the
 * void. A bill counts from its own date, paid or not, as it does in the books;
 * so the payment of one is never counted here, or its cost would count twice.
 * A carried-in bill has no lines: the books had its cost before bills were
 * kept.
 *
 * To count only what is paid instead, this is the one place to change: a
 * reading of bill_applications by the payments' dates, in place of the bills'
 * lines by the bills'.
 */
final class BillCosts
{
    /** The document type => its table, its lines' table, their column naming it, its date's column, and which way it counts. */
    private const DOCUMENTS = [
        VendorBill::DOCUMENT_TYPE => ['vendor_bills', 'vendor_bill_lines', 'vendor_bill_id', 'bill_date', 1],
        VendorCredit::DOCUMENT_TYPE => ['vendor_credits', 'vendor_credit_lines', 'vendor_credit_id', 'credit_date', -1],
    ];

    /** @return array<int, Money> by account id */
    public static function byAccount(int $contactId, string $from, string $to): array
    {
        $totals = [];

        foreach (self::DOCUMENTS as $type => [$table, $lines, $column, $date, $way]) {
            $sums = DB::table($table)->join($lines, "{$lines}.{$column}", '=', "{$table}.id")
                ->where("{$table}.contact_id", $contactId)->where("{$table}.{$date}", '>=', $from)->where("{$table}.{$date}", '<=', $to)
                ->whereNotIn("{$table}.id", DB::table('voids')->select('document_id')->where('document_type', $type))
                ->groupBy("{$lines}.account_id")->select("{$lines}.account_id", DB::raw("SUM({$lines}.amount_minor) AS total"))->get();

            foreach ($sums as $sum) {
                $amount = Money::ofMinor((string) $sum->total);
                $totals[(int) $sum->account_id] = ($totals[(int) $sum->account_id] ?? Money::zero())->plus($way === 1 ? $amount : $amount->negated());
            }
        }

        return $totals;
    }
}
