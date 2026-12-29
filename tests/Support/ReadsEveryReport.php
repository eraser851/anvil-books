<?php

namespace Tests\Support;

use App\Bills\Payables;
use App\Invoicing\Receivables;
use App\Invoicing\SalesTaxSummary;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\Earnings;
use App\Ledger\Reports\GeneralLedger;
use App\Ledger\Reports\IncomeStatement;
use App\Ledger\Reports\TrialBalance;

/**
 * The ten reports of the books as plain values, to compare before and after
 * something that must not change one, or that must change them as another thing
 * does. Used with SnapshotsBooks.
 */
trait ReadsEveryReport
{
    /** @return array<string, mixed> the reports of a period, and those of a day on that day and on the period's last */
    protected function everyReport(string $from, string $to, string $day): array
    {
        $reports = [
            'the income statement' => app(IncomeStatement::class)->between($from, $to),
            'the sales tax summary' => app(SalesTaxSummary::class)->between($from, $to),
            'the general ledger' => app(GeneralLedger::class)->between($from, $to),
        ];

        foreach ([$day, $to] as $on) {
            $byContact = app(ByContact::class)->on($on);
            $reports += [
                "the trial balance on {$on}" => app(TrialBalance::class)->on($on),
                "the balance sheet on {$on}" => app(BalanceSheet::class)->on($on),
                "retained earnings on {$on}" => app(Earnings::class)->on($on),
                "receivables by contact on {$on}" => $byContact->receivables,
                "payables by contact on {$on}" => $byContact->payables,
                "receivables by age on {$on}" => app(Receivables::class)->agingOn($on),
                "what is owed by age on {$on}" => app(Payables::class)->owedOn($on),
            ];
        }

        return array_map(self::plain(...), $reports);
    }
}
