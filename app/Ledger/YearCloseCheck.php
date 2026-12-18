<?php

namespace App\Ledger;

/**
 * One item of the year close checklist (the framework plan's section F). Each
 * gives a value, kept in the lock change's checklist under its key, and
 * whether it passes; a year close is refused unless every item passes. A later
 * version adds its own item (for example "no invoice draft dated in the year")
 * by registering it with YearCloseChecks.
 */
interface YearCloseCheck
{
    /** The key in the checklist ("trial_balance_balances"). */
    public function key(): string;

    /** The value to keep, and whether it passes, for the fiscal year from $start to $end. */
    public function run(int $fiscalYear, string $start, string $end): YearCloseResult;
}
