<?php

namespace App\Http\Expenses;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Expenses\PaidToVendors;

/**
 * What was paid to each vendor in a year, as a CSV (Expenses › Year totals,
 * Download CSV): the page's rows and columns, the year on each, and its
 * totals last, as the ledger's reports write theirs.
 *
 *   Year, Vendor, By bank, By card, Total
 */
final class PaidToVendorsCsv
{
    public const HEADER = ['Year', 'Vendor', 'By bank', 'By card', 'Total'];

    /**
     * @param  array{year: int, rows: list<array{contact_id: int|null, vendor: string|null, by_bank: Money, by_card: Money, total: Money}>, by_bank: Money, by_card: Money, total: Money}  $totals  PaidToVendors::in()
     */
    public static function contents(array $totals): string
    {
        $csv = new CsvWriter(self::HEADER);

        foreach ($totals['rows'] as $row) {
            $csv->row([$totals['year'], $row['vendor'] ?? PaidToVendors::NO_VENDOR, $row['by_bank'], $row['by_card'], $row['total']]);
        }

        return $csv->row([$totals['year'], 'Totals', $totals['by_bank'], $totals['by_card'], $totals['total']])->contents();
    }
}
