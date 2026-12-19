<?php

namespace Tests\Feature\Ledger;

use App\History\Action;
use App\Ledger\Balances;
use App\Ledger\Refused;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The proof of the posting engine (order step 7): the whole fixture year,
 * posted through the services (see ReplaysTheLarkspurYear), ends in exactly
 * the ledger the fixture worked out by hand (expected.json): every entry's
 * number, the sixteen attempts refused for the reasons the fixture names (or
 * answered with the entry already posted) with nothing written, the balances
 * at every month end, receivables and payables by contact, the lock history
 * and both year closes; then anvil:ledger:check passes and the history holds
 * one line per material write.
 *
 * Balances are summed from the lines here, in the test's own code; the
 * reports are a later step. Runs on whichever engine ANVIL_TEST_DB selects.
 */
class LarkspurReplayTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    /** What one replay found, for the assertions. */
    private array $found = [];

    /** @return array<string, int> table => rows, and every sequence's next number */
    private function footprint(): array
    {
        $tables = ['ledger_entries', 'ledger_lines', 'lock_changes', 'activity_history', 'journal_drafts', 'journal_draft_lines', 'sequences'];
        $counts = array_combine($tables, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));

        foreach (DB::table('sequences')->get() as $sequence) {
            $counts["next {$sequence->key}"] = (int) $sequence->next_number;
        }

        return $counts;
    }

    private function replay(): void
    {
        $year = self::larkspurYear();
        $expected = self::larkspurExpected();
        $expectedEntries = array_column($expected['entries'], null, 'key');
        $expectedAttempts = array_column($expected['not_posted'], null, 'key');
        $entriesByKey = array_column($year['entries'], null, 'key');
        $entryIds = [];

        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->found = ['numbers' => 0, 'refused' => 0, 'returned' => 0, 'lock_changes' => 0];

        foreach ($year['entries'] as $entry) {
            $this->stepOn($entry['posted_on']);
            $posted = $this->postLarkspurEntry($entry, $entryIds);
            $want = $expectedEntries[$entry['key']];

            $this->assertTrue($posted->wasRecentlyCreated, "{$entry['key']} posted a new entry");
            $this->assertSame($want['id'], $posted->id, "{$entry['key']}'s id");
            $this->assertSame($want['number'], $posted->number, "{$entry['key']}'s number");
            $this->assertSame([$want['source']['type'], $want['source']['id'], $want['source']['event']], [$posted->source_type, $posted->source_id, $posted->source_event], "{$entry['key']}'s source");
            $this->assertSame($want['kind'], $posted->kind);
            $entryIds[$entry['key']] = $posted->id;
            $this->found['numbers']++;

            foreach ($year['not_posted'] as $index => $attempt) {
                if ($attempt['after'] !== $entry['key']) {
                    continue;
                }

                $this->stepOn($attempt['attempted_on']);
                $before = $this->footprint();
                $outcome = $this->attemptLarkspurCase($attempt, $entryIds, $entriesByKey, $index + 1);

                $this->assertSame($before, $this->footprint(), "{$attempt['key']} wrote nothing");
                $this->assertSame($expectedAttempts[$attempt['key']]['closed_through_then'], $this->closedThroughNow(), "{$attempt['key']} met the lock the fixture says");

                if ($attempt['outcome'] === 'returns_existing') {
                    $this->assertInstanceOf(LedgerEntry::class, $outcome, $attempt['key']);
                    $this->assertFalse($outcome->wasRecentlyCreated);
                    $this->assertSame($expectedAttempts[$attempt['key']]['returns'], $outcome->number);
                    $this->found['returned']++;
                } else {
                    $this->assertInstanceOf(Refused::class, $outcome, "{$attempt['key']} is refused");
                    $this->assertNotSame([], array_intersect($outcome->reasons(), $attempt['refused_because']), "{$attempt['key']}: refused for ".implode(', ', $outcome->reasons()));
                    $this->assertSame([], array_diff($outcome->reasons(), $attempt['refused_because']), "{$attempt['key']}: only the fixture's reasons, not ".implode(', ', $outcome->reasons()));
                    $this->assertNotSame('', $outcome->getMessage());
                    $this->found['refused']++;
                }
            }

            foreach ($year['lock_changes'] as $change) {
                if ($change['after_entry'] !== $entry['key']) {
                    continue;
                }

                $this->stepOn($change['changed_on']);
                $row = $this->makeLarkspurLockChange($change);
                $this->assertSame($change['closed_through'], $row->closed_through);
                $this->found['lock_changes']++;
            }
        }
    }

    private function closedThroughNow(): ?string
    {
        $through = LockChange::query()->orderByDesc('id')->value('closed_through');

        return $through === null ? null : substr((string) $through, 0, 10);
    }

    /**
     * Each account's balance as the fixture's trial balance shows it, worked
     * out from the lines here: balance sheet accounts from every line to the
     * date; income and expense for the fiscal year (calendar) to the date;
     * retained earnings plus the net income of earlier years.
     *
     * @return array<string, int> code => signed balance, none at zero
     */
    private function balancesFromTheLines(string $asOf): array
    {
        $yearStart = substr($asOf, 0, 4).'-01-01';
        $rows = DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->where('ledger_lines.entry_date', '<=', $asOf)
            ->get(['ledger_accounts.code', 'ledger_accounts.type', 'ledger_lines.amount_minor', 'ledger_lines.entry_date']);

        $balances = [];
        $earlierProfit = 0;

        foreach ($rows as $row) {
            $amount = (int) $row->amount_minor;
            $earlier = substr((string) $row->entry_date, 0, 10) < $yearStart;

            if (in_array($row->type, ['income', 'expense'], true)) {
                if ($earlier) {
                    $earlierProfit -= $amount;

                    continue;
                }
            }

            $balances[$row->code] = ($balances[$row->code] ?? 0) + $amount;
        }

        if ($earlierProfit !== 0) {
            $balances['3800'] = ($balances['3800'] ?? 0) - $earlierProfit;
        }

        return array_filter($balances, static fn (int $balance): bool => $balance !== 0);
    }

    /** @return array<string, int> contact name => balance on the account with the role, none at zero */
    private function byContact(string $code, string $asOf): array
    {
        $rows = DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->join('contacts', 'contacts.id', '=', 'ledger_lines.contact_id')
            ->where('ledger_accounts.code', $code)
            ->where('ledger_lines.entry_date', '<=', $asOf)
            ->get(['contacts.name', 'ledger_lines.amount_minor']);

        $sums = [];

        foreach ($rows as $row) {
            $sums[$row->name] = ($sums[$row->name] ?? 0) + (int) $row->amount_minor;
        }

        return array_filter($sums, static fn (int $sum): bool => $sum !== 0);
    }

    public function test_the_whole_year_posts_through_the_services_as_the_fixture_worked_it_out(): void
    {
        $this->replay();
        $year = self::larkspurYear();
        $expected = self::larkspurExpected();

        // Every entry, numbered as expected; every attempt refused or answered; every lock change made.
        $this->assertSame(112, $this->found['numbers']);
        $this->assertSame(15, $this->found['refused']);
        $this->assertSame(1, $this->found['returned']);
        $this->assertSame(6, $this->found['lock_changes']);
        $this->assertSame(array_column($expected['entries'], 'number'), LedgerEntry::query()->orderBy('id')->pluck('number')->all());
        $this->assertSame($expected['counts']['lines'], DB::table('ledger_lines')->count());

        // Each entry's lines, line by line, as expected.json has them.
        $codes = DB::table('ledger_accounts')->pluck('code', 'id')->all();
        $names = DB::table('contacts')->pluck('name', 'id')->all();

        foreach ($expected['entries'] as $want) {
            $lines = DB::table('ledger_lines')->where('entry_id', $want['id'])->orderBy('line_no')->get()->map(static fn (object $line): array => [
                'line_no' => (int) $line->line_no,
                'account' => $codes[$line->account_id],
                'debit' => max(0, (int) $line->amount_minor),
                'credit' => max(0, -(int) $line->amount_minor),
                'contact' => $line->contact_id === null ? null : $names[$line->contact_id],
            ])->all();

            $this->assertSame($want['lines'], $lines, "{$want['number']}'s lines");
            $this->assertSame($want['date'], substr((string) LedgerEntry::query()->whereKey($want['id'])->value('entry_date'), 0, 10));
            $this->assertSame($want['reverses'], LedgerEntry::query()->whereKey($want['id'])->first()?->reverses?->number);
        }

        // The balance of every account at every report date, summed from the lines.
        $balances = app(Balances::class);
        $compared = 0;

        foreach ($expected['trial_balances'] as $date => $trialBalance) {
            $want = [];

            foreach ($trialBalance['rows'] as $row) {
                $want[$row['code']] = $row['debit'] - $row['credit'];
            }

            $want = $this->sortedByCode($want);
            $this->assertSame($want, $this->sortedByCode($this->balancesFromTheLines($date)), "every balance at {$date}");

            // The year close's own sums (Balances) agree.
            $fromService = [];
            foreach ($balances->trialBalance($date) as $id => $balance) {
                $fromService[$codes[$id]] = $balance->minor();
            }
            $this->assertSame($want, $this->sortedByCode($fromService), "Balances::trialBalance at {$date}");
            $totals = $balances->trialBalanceTotals($date);
            $this->assertSame([$trialBalance['debit_total'], $trialBalance['credit_total']], [$totals['debits']->minor(), $totals['credits']->minor()]);
            $compared += count($want);
        }

        $this->assertGreaterThan(300, $compared);

        // Receivables and payables by contact.
        foreach ($expected['receivables'] as $date => $receivables) {
            $this->assertEquals($receivables['by_contact'], $this->byContact('1200', $date), "receivables at {$date}");
            $this->assertSame($receivables['total'], array_sum($this->byContact('1200', $date)));
        }

        foreach ($expected['payables'] as $date => $payables) {
            $this->assertEquals($payables['by_contact'], array_map(static fn (int $sum): int => -$sum, $this->byContact('2100', $date)), "payables at {$date}");
        }

        // The lock history: each row, and what the lock was before it.
        $rows = LockChange::query()->orderBy('id')->get();
        $this->assertCount(6, $rows);

        foreach ($expected['lock_changes'] as $index => $want) {
            $row = $rows[$index];
            $history = HistoryEntry::query()->where('subject_type', Action::SUBJECT_LOCK)->where('subject_id', $row->id)->sole();
            $fromYear = $year['lock_changes'][$index];

            $this->assertSame([$want['kind'], $want['closed_through'], $want['fiscal_year'], $want['reason'], $want['changed_on']], [$row->kind, $row->closed_through, $row->fiscal_year, $row->reason, $row->changed_at->format('Y-m-d')], $want['key']);
            // The checklist is a JSON column, and MySQL hands a JSON object back with its keys in its own order: the keys are sorted here, the values still compared exactly.
            $this->assertSame($this->keysSorted($fromYear['checklist']), $this->keysSorted($row->checklist), "{$want['key']}'s checklist");
            $this->assertSame($want['closed_through_before'], $history->old_values['closed_through'], "{$want['key']}: closed through before");
            $this->assertSame(1, (int) $row->changed_by);

            if ($want['kind'] === 'year_close') {
                $this->assertSame(Action::YEAR_CLOSED, $history->action);
                $this->assertSame(
                    array_diff_key($expected['year_closes'][$want['key']], ['closed_through' => true]),
                    $history->new_values['record'],
                    "{$want['key']}'s record",
                );
                $this->assertSame($expected['year_closes'][$want['key']]['closed_through'], $row->closed_through);
            }
        }

        // The ledger check passes on the ledger the services wrote.
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 112 entries and 467 lines checked', $output);

        // One history line per material write: each account and contact added, the account retired, each entry posted (or reversed), each draft made and posted, each lock change.
        $actions = HistoryEntry::query()->get()->countBy('action')->all();
        ksort($actions);
        $this->assertSame([
            Action::CONTACT_CREATED => 10,
            Action::DRAFT_CREATED => 108,
            Action::DRAFT_POSTED => 108,
            Action::ENTRY_POSTED => 109,
            Action::ENTRY_REVERSED => 3,
            Action::BOOKS_CLOSED => 3,
            Action::BOOKS_REOPENED => 1,
            Action::YEAR_CLOSED => 2,
            Action::ACCOUNT_CREATED => 33,
            Action::ACCOUNT_RETIRED => 1,
        ], array_merge(array_fill_keys([Action::CONTACT_CREATED, Action::DRAFT_CREATED, Action::DRAFT_POSTED, Action::ENTRY_POSTED, Action::ENTRY_REVERSED, Action::BOOKS_CLOSED, Action::BOOKS_REOPENED, Action::YEAR_CLOSED, Action::ACCOUNT_CREATED, Action::ACCOUNT_RETIRED], 0), $actions));
        $this->assertSame(378, HistoryEntry::query()->count());
        $this->assertSame(0, HistoryEntry::query()->where('user_id', '!=', 1)->orWhereNull('user_id')->count(), 'every line names the owner');

        // The sequences end where the numbers end: OB-0001 and J-0111, nothing taken by a refused attempt.
        $this->assertSame(['journal' => 112, 'opening' => 2], DB::table('sequences')->orderBy('key')->pluck('next_number', 'key')->map(static fn (mixed $next): int => (int) $next)->all());
    }

    /**
     * @param  array<string, int>  $balances
     * @return array<string, int>
     */
    private function sortedByCode(array $balances): array
    {
        ksort($balances, SORT_STRING);

        return $balances;
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function keysSorted(?array $values): ?array
    {
        if ($values !== null) {
            ksort($values, SORT_STRING);
        }

        return $values;
    }
}
