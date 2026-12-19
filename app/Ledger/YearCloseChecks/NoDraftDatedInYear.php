<?php

namespace App\Ledger\YearCloseChecks;

use App\Ledger\YearCloseCheck;
use App\Ledger\YearCloseResult;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;

/**
 * No draft that has not posted is dated in the year (it would be locked out
 * by the close): no journal draft that has not posted, and no invoice draft
 * that has not been issued (the invoicing plan's framework ask 10). The value
 * is how many there are, both kinds together.
 */
final class NoDraftDatedInYear implements YearCloseCheck
{
    public function key(): string
    {
        return 'drafts_dated_in_year';
    }

    public function run(int $fiscalYear, string $start, string $end): YearCloseResult
    {
        $journal = JournalDraft::query()
            ->whereNull('posted_entry_id')
            ->where('entry_date', '>=', $start)
            ->where('entry_date', '<=', $end)
            ->count();

        $invoice = InvoiceDraft::query()
            ->whereNull('issued_invoice_id')
            ->where('issue_date', '>=', $start)
            ->where('issue_date', '<=', $end)
            ->count();

        $count = $journal + $invoice;
        $sentences = [];

        if ($journal > 0) {
            $sentences[] = sprintf(
                '%d journal %s dated in fiscal year %d %s not posted: post or discard %s first.',
                $journal,
                $journal === 1 ? 'draft' : 'drafts',
                $fiscalYear,
                $journal === 1 ? 'is' : 'are',
                $journal === 1 ? 'it' : 'them',
            );
        }

        if ($invoice > 0) {
            $sentences[] = sprintf(
                '%d invoice %s dated in fiscal year %d %s not issued: issue or discard %s first.',
                $invoice,
                $invoice === 1 ? 'draft' : 'drafts',
                $fiscalYear,
                $invoice === 1 ? 'is' : 'are',
                $invoice === 1 ? 'it' : 'them',
            );
        }

        return new YearCloseResult($count, $count === 0, $count === 0 ? null : implode(' ', $sentences));
    }
}
