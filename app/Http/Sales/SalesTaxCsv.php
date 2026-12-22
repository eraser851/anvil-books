<?php

namespace App\Http\Sales;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Invoicing\SalesTaxSummary;

/**
 * The sales tax summary as a CSV (Sales › Sales tax, Download CSV): one row
 * per rate and figure for the dates asked for, then the same for each month
 * in them, then the account check, with a row for each sales tax payment (and
 * void of one) dated in them. Amounts are plain decimals on the side
 * that raises the tax owed, so a minus lowers it (the page's brackets).
 *
 *   Dates, Rate, Figure, Invoices, Less credit notes, Less voids, Net
 */
final class SalesTaxCsv
{
    public const HEADER = ['Dates', 'Rate', 'Figure', 'Invoices', 'Less credit notes', 'Less voids', 'Net'];

    /**
     * @param  array<string, mixed>  $summary  SalesTaxSummary::between()
     * @param  list<array<string, mixed>>  $months  SalesTaxSummary::byMonth()
     */
    public static function contents(array $summary, array $months): string
    {
        $csv = new CsvWriter(self::HEADER);
        self::figures($csv, "{$summary['from']} to {$summary['to']}", $summary);

        foreach ($months as $month) {
            self::figures($csv, (string) $month['month'], $month);
        }

        if ($summary['account'] !== null) {
            $account = "{$summary['account']['code']} {$summary['account']['name']}";
            $dates = "{$summary['from']} to {$summary['to']}";
            $csv->row([$dates, null, "{$account} moved by the invoices, credit notes and voids", null, null, null, Money::ofMinor($summary['account_moved_by_documents'])]);

            foreach ($summary['paid_over'] as $payment) {
                $csv->row([$dates, null, "{$account} paid over by {$payment['payment']}, {$payment['date']}, {$payment['entry']}, to {$payment['agency']}", null, null, null, Money::ofMinor(-$payment['paid_over'])]);
            }

            foreach ($summary['other_entries'] as $entry) {
                $csv->row([$dates, null, "{$account} moved by {$entry['entry']}, {$entry['date']}: {$entry['memo']}", null, null, null, Money::ofMinor($entry['amount'])]);
            }

            $csv->row([$dates, null, "{$account} moved in all", null, null, null, Money::ofMinor($summary['account_moved'])]);
            $csv->row([$dates, null, 'Net sales tax charged less what invoicing moved the account', null, null, null, Money::ofMinor($summary['difference'])]);
        }

        return $csv->contents();
    }

    /** @param array<string, mixed> $summary */
    private static function figures(CsvWriter $csv, string $dates, array $summary): void
    {
        foreach ($summary['by_rate'] as $rate) {
            foreach (SalesTaxSummary::FIGURES as $figure) {
                $csv->row([
                    $dates,
                    $rate['rate'] ?? 'No rate',
                    SalesTaxSummary::FIGURE_LABELS[$figure],
                    Money::ofMinor($rate['invoices'][$figure]),
                    Money::ofMinor($rate['credit_notes'][$figure]),
                    Money::ofMinor($rate['voids'][$figure]),
                    Money::ofMinor($rate['net'][$figure]),
                ]);
            }
        }
    }
}
