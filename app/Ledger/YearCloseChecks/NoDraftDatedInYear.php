<?php

namespace App\Ledger\YearCloseChecks;

use App\Ledger\YearCloseCheck;
use App\Ledger\YearCloseResult;
use App\Models\JournalDraft;

/** No journal draft that has not posted is dated in the year (it would be locked out by the close). The value is how many there are. */
final class NoDraftDatedInYear implements YearCloseCheck
{
    public function key(): string
    {
        return 'drafts_dated_in_year';
    }

    public function run(int $fiscalYear, string $start, string $end): YearCloseResult
    {
        $count = JournalDraft::query()
            ->whereNull('posted_entry_id')
            ->where('entry_date', '>=', $start)
            ->where('entry_date', '<=', $end)
            ->count();

        return new YearCloseResult($count, $count === 0, $count === 0 ? null : sprintf(
            '%d journal %s dated in fiscal year %d %s not posted: post or discard %s first.',
            $count,
            $count === 1 ? 'draft' : 'drafts',
            $fiscalYear,
            $count === 1 ? 'is' : 'are',
            $count === 1 ? 'it' : 'them',
        ));
    }
}
