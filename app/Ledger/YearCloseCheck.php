<?php

namespace App\Ledger;

/**
 * One item of the year close checklist (the framework plan's section F). Each
 * gives a value, kept in the lock change's checklist under its key, and
 * whether it passes; a year close is refused unless every item passes. A later
 * version adds its own item by registering it with YearCloseChecks. (Invoice
 * drafts count in the drafts item, NoDraftDatedInYear, so the checklist's keys
 * stay as they are.)
 */
interface YearCloseCheck
{
    /** The key in the checklist ("trial_balance_balances"). */
    public function key(): string;

    /** The value to keep, and whether it passes, for the fiscal year from $start to $end. */
    public function run(int $fiscalYear, string $start, string $end): YearCloseResult;
}
