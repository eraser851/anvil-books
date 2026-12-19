<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use App\Http\Books\Choices;
use App\Http\Controllers\Controller;
use App\Ledger\Dates;
use App\Ledger\EntrySources;
use App\Ledger\Reports\Journal;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The journal: every posted entry in date order, for a period and,
 * optionally, one account (mockups/books-0.6, journal and journal-empty),
 * read from the journal report (App\Ledger\Reports\Journal), and its CSV. An
 * entry posted by a document is named after it ("Invoice INV-1045"), linked
 * to the document's page where it has one (App\Ledger\EntrySources).
 * Without dates it shows the month of the newest entry, or this month.
 */
class JournalController extends Controller
{
    public function index(Request $request, Journal $journal, EntrySources $sources): Response
    {
        if (! LedgerEntry::query()->exists()) {
            return response()->view('books.journal.empty');
        }

        [$from, $to, $account] = $this->period($request);
        $report = $journal->between($from, $to, $account);

        return response()->view('books.journal.index', [
            'report' => $report,
            'accounts' => Choices::allAccounts(),
            'sources' => $sources->describe(array_column($report->entries, 'entry')),
        ]);
    }

    public function export(Request $request, Journal $journal): Response
    {
        [$from, $to, $account] = $this->period($request);

        return self::csv($journal->between($from, $to, $account)->csv(), "journal-{$from}-to-{$to}.csv");
    }

    /** @return array{0: string, 1: string, 2: int|null} */
    private function period(Request $request): array
    {
        $from = (string) $request->query('from', '');
        $to = (string) $request->query('to', '');

        if (! Dates::isDate($from) || ! Dates::isDate($to)) {
            $newest = LedgerEntry::query()->max('entry_date');
            $month = $newest !== null ? Dates::plain((string) $newest) : Clock::date();
            $from = substr($month, 0, 8).'01';
            $to = Dates::monthEnd($month);
        }

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $account = $request->query('account');
        $account = is_string($account) && ctype_digit($account) && LedgerAccount::query()->whereKey((int) $account)->exists() ? (int) $account : null;

        return [$from, $to, $account];
    }

    /** A CSV download. */
    public static function csv(string $contents, string $name): Response
    {
        return response($contents, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
