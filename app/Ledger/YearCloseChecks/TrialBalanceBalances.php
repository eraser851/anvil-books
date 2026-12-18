<?php

namespace App\Ledger\YearCloseChecks;

use App\Ledger\Balances;
use App\Ledger\YearCloseCheck;
use App\Ledger\YearCloseResult;

/** The trial balance at the year's last day balances: its debit and credit totals are equal. */
final class TrialBalanceBalances implements YearCloseCheck
{
    public function __construct(private readonly Balances $balances) {}

    public function key(): string
    {
        return 'trial_balance_balances';
    }

    public function run(int $fiscalYear, string $start, string $end): YearCloseResult
    {
        $totals = $this->balances->trialBalanceTotals($end);
        $balances = $totals['debits']->equals($totals['credits']);

        return new YearCloseResult($balances, $balances, $balances ? null : sprintf(
            'The trial balance at %s does not balance: debits %s, credits %s.',
            $end,
            $totals['debits']->format(),
            $totals['credits']->format(),
        ));
    }
}
