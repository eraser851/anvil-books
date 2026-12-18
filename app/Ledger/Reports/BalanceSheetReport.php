<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Ledger\Chart;
use App\Models\LedgerAccount;

/**
 * A balance sheet, as BalanceSheet worked it out. $sections: for "asset",
 * "liability" and "equity", the subtypes that have a balance, in the chart's
 * order, each with its rows (account, amount on the section's side) and its
 * total. Equity's total includes retained earnings and net income this year.
 */
final readonly class BalanceSheetReport
{
    /**
     * @param  array<string, array<string, array{rows: list<array{account: LedgerAccount, amount: Money}>, total: Money}>>  $sections
     */
    public function __construct(
        public string $date,
        public array $sections,
        public Money $retainedEarnings,
        public Money $retainedEarningsPosted,
        public Money $earlierYearsNetIncome,
        public Money $netIncomeThisYear,
        public string $yearStart,
        public Money $totalAssets,
        public Money $totalLiabilities,
        public Money $totalEquity,
    ) {}

    public function totalLiabilitiesAndEquity(): Money
    {
        return $this->totalLiabilities->plus($this->totalEquity);
    }

    /** Assets equal liabilities plus equity. */
    public function balances(): bool
    {
        return $this->totalAssets->equals($this->totalLiabilitiesAndEquity());
    }

    /**
     * Section, group, code, account, amount: an amount in brackets on the
     * statement is below zero here. The worked-out lines and the totals have no code.
     */
    public function csv(): string
    {
        $csv = new CsvWriter(['Section', 'Group', 'Code', 'Account', 'Amount']);
        $names = ['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity'];

        foreach ($this->sections as $type => $groups) {
            foreach ($groups as $subtype => $group) {
                foreach ($group['rows'] as $row) {
                    $csv->row([$names[$type], Chart::SUBTYPE_LABELS[$subtype], $row['account']->code, $row['account']->name, $row['amount']]);
                }
            }

            if ($type === 'equity') {
                $csv->row(['Equity', 'Earnings', null, 'Retained earnings, worked out', $this->retainedEarnings]);
                $csv->row(['Equity', 'Earnings', null, 'Net income this year', $this->netIncomeThisYear]);
            }

            $csv->row([$names[$type], null, null, 'Total '.mb_strtolower($names[$type]), match ($type) {
                'asset' => $this->totalAssets,
                'liability' => $this->totalLiabilities,
                default => $this->totalEquity,
            }]);
        }

        return $csv->row([null, null, null, 'Total liabilities and equity', $this->totalLiabilitiesAndEquity()])->contents();
    }
}
