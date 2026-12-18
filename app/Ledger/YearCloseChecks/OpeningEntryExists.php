<?php

namespace App\Ledger\YearCloseChecks;

use App\Ledger\Lock;
use App\Ledger\YearCloseCheck;
use App\Ledger\YearCloseResult;

/** The opening entry exists (one that is not reversed), so the books have a start date. */
final class OpeningEntryExists implements YearCloseCheck
{
    public function __construct(private readonly Lock $lock) {}

    public function key(): string
    {
        return 'opening_entry_exists';
    }

    public function run(int $fiscalYear, string $start, string $end): YearCloseResult
    {
        $exists = $this->lock->booksStart() !== null;

        return new YearCloseResult($exists, $exists, $exists ? null : 'There is no opening entry, so the books have no start date.');
    }
}
