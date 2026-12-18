<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Ledger\Balances;
use App\Ledger\Chart;
use App\Ledger\Dates;

/**
 * The balance sheet on a date (the framework plan's section H): assets,
 * liabilities and equity, each grouped by subtype in the chart's order, with
 * every account that has a balance; then retained earnings worked out (what
 * is posted to the role account plus every earlier fiscal year's net income;
 * no closing entry) and net income this year; the totals; and the equation,
 * assets equal liabilities plus equity.
 *
 * Amounts are shown on the section's side: an asset as a debit, a liability
 * or equity as a credit. An amount below zero is on the other side, shown in
 * brackets: accumulated depreciation and owner's draws, which count down, a
 * loss, or a balance that went the wrong way. The account with the retained
 * earnings role is not listed with the other equity accounts: it is the
 * worked-out line.
 */
final class BalanceSheet
{
    /** The statement's sections: each type and the side its amounts are shown on. */
    public const SECTIONS = ['asset' => 'debit', 'liability' => 'credit', 'equity' => 'credit'];

    public function __construct(
        private readonly Balances $balances,
        private readonly Earnings $earnings,
    ) {}

    public function on(string $date): BalanceSheetReport
    {
        Dates::require($date);
        $accounts = Earnings::accounts();
        $all = $this->balances->asOf($date);
        $earnings = $this->earnings->on($date);
        $retained = $this->earnings->roleAccount('retained_earnings');

        $sections = array_fill_keys(array_keys(self::SECTIONS), []);
        $totals = array_fill_keys(array_keys(self::SECTIONS), Money::zero());

        foreach (array_keys(Chart::SUBTYPES) as $subtype) {
            foreach ($accounts as $id => $account) {
                if ($account->subtype !== $subtype || ! isset(self::SECTIONS[$account->type]) || $retained?->id === $id) {
                    continue;
                }

                $balance = $all[$id] ?? Money::zero();

                if ($balance->isZero()) {
                    continue;
                }

                $shown = self::SECTIONS[$account->type] === 'debit' ? $balance : $balance->negated();
                $sections[$account->type][$subtype]['rows'][] = ['account' => $account, 'amount' => $shown];
                $sections[$account->type][$subtype]['total'] = ($sections[$account->type][$subtype]['total'] ?? Money::zero())->plus($shown);
                $totals[$account->type] = $totals[$account->type]->plus($shown);
            }
        }

        $totalEquity = $totals['equity']->plus($earnings['total'])->plus($earnings['this_year']);

        return new BalanceSheetReport(
            date: $date,
            sections: $sections,
            retainedEarnings: $earnings['total'],
            retainedEarningsPosted: $earnings['posted'],
            earlierYearsNetIncome: $earnings['earlier_years'],
            netIncomeThisYear: $earnings['this_year'],
            yearStart: $earnings['year_start'],
            totalAssets: $totals['asset'],
            totalLiabilities: $totals['liability'],
            totalEquity: $totalEquity,
        );
    }
}
