<?php

namespace App\Http\Expenses;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Models\Contact;
use App\Models\LedgerAccount;

/**
 * The vendors as a CSV (Expenses › Vendors, Download CSV): the page's rows and
 * columns, a retired vendor's among them.
 *
 *   Vendor, Default account, Paid in 2027, Paid in 2026, Payables owed
 */
final class VendorsCsv
{
    /**
     * @param  list<array{contact: Contact, default_account: LedgerAccount|null, paid_this_year: Money, paid_last_year: Money, payables: Money}>  $vendors  VendorReading::all()
     * @param  int  $year  this year
     */
    public static function contents(array $vendors, int $year): string
    {
        $csv = new CsvWriter(['Vendor', 'Default account', "Paid in {$year}", 'Paid in '.($year - 1), 'Payables owed']);

        foreach ($vendors as $row) {
            $csv->row([
                $row['contact']->name,
                $row['default_account'] === null ? null : ExpenseWords::account($row['default_account']),
                $row['paid_this_year'],
                $row['paid_last_year'],
                $row['payables'],
            ]);
        }

        return $csv->contents();
    }
}
