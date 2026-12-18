<?php

namespace Tests\Support;

use App\Contacts\Contacts;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Ledger\YearClose;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use App\Models\User;
use App\Opening\OpeningBalances;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Posts the ledger fixture (tests/Support/LarkspurYear) through the services,
 * as a person would, in posting order: the opening entry, each journal entry
 * as a draft that is then posted, the reversals, the closes, the year close,
 * January 2027, the reopen with its reason, the late bill and the second year
 * close; and between them the sixteen attempts that must not post. Before
 * each step the clock is set to that step's day (noon, plus a second for each
 * earlier step that day).
 *
 * The chart and the contacts are added through their services, and the
 * opening entry through the opening balances' service (the form's).
 */
trait ReplaysTheLarkspurYear
{
    use WritesTheLarkspurLedger;

    /** @var array<string, int> account code => id */
    protected array $accountIds = [];

    /** @var array<string, int> contact key => id */
    protected array $contactIds = [];

    /** @var array<string, int> how many steps each day has had, for the clock */
    private array $stepsOnDay = [];

    /** The owner (user 1) signed in, so every row names who did it. */
    protected function signInTheOwner(): User
    {
        DB::table('users')->insertOrIgnore(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);
        $owner = User::query()->findOrFail(1);
        $this->actingAs($owner);

        return $owner;
    }

    /**
     * The fixture's 33 accounts and 10 contacts, added through the chart's and
     * the contacts' services (one history line each). 6110 Trade show fees is
     * retired through the service with the clock at the start of its
     * retirement day, then the clock goes back.
     */
    protected function loadTheLarkspurChart(): void
    {
        $year = self::larkspurYear();
        $chart = app(ChartOfAccounts::class);

        foreach ($year['accounts'] as $account) {
            $this->accountIds[$account['code']] = $chart->create([
                'code' => $account['code'],
                'name' => $account['name'],
                'type' => $account['type'],
                'subtype' => $account['subtype'],
                'contra' => $account['contra'],
                'role' => $account['role'],
            ])->id;
        }

        foreach ($year['accounts'] as $account) {
            if (isset($account['retired_on'])) {
                $this->travelTo(CarbonImmutable::parse($account['retired_on'].' 00:00:00', 'UTC'));
                $chart->retire($this->accountIds[$account['code']]);
                $this->travelBack();
            }
        }

        foreach ($year['contacts'] as $contact) {
            $this->contactIds[$contact['key']] = app(Contacts::class)->create([
                'name' => $contact['name'],
                'is_customer' => $contact['is_customer'],
                'is_vendor' => $contact['is_vendor'],
            ])->id;
        }
    }

    /**
     * The whole year through the services, in the fixture's order, with no
     * assertions (LarkspurReplayTest makes them): the owner signed in, the
     * chart and contacts, every entry, every attempt that must not post, and
     * every lock change. Leaves the clock on the last step's day.
     *
     * @return array<string, int> entry key => id
     */
    protected function replayTheLarkspurYear(): array
    {
        $year = self::larkspurYear();
        $entriesByKey = array_column($year['entries'], null, 'key');
        $entryIds = [];

        $this->signInTheOwner();
        $this->loadTheLarkspurChart();

        foreach ($year['entries'] as $entry) {
            $this->stepOn($entry['posted_on']);
            $entryIds[$entry['key']] = $this->postLarkspurEntry($entry, $entryIds)->id;

            foreach ($year['not_posted'] as $index => $attempt) {
                if ($attempt['after'] === $entry['key']) {
                    $this->stepOn($attempt['attempted_on']);
                    $this->attemptLarkspurCase($attempt, $entryIds, $entriesByKey, $index + 1);
                }
            }

            foreach ($year['lock_changes'] as $change) {
                if ($change['after_entry'] === $entry['key']) {
                    $this->stepOn($change['changed_on']);
                    $this->makeLarkspurLockChange($change);
                }
            }
        }

        return $entryIds;
    }

    /** Set the clock to the next moment of a day: noon, plus a second for each earlier step that day. */
    protected function stepOn(string $day): void
    {
        $second = $this->stepsOnDay[$day] = ($this->stepsOnDay[$day] ?? -1) + 1;
        $this->travelTo(CarbonImmutable::parse($day.' 12:00:00', 'UTC')->addSeconds($second));
    }

    /**
     * The fixture's lines as the services take them.
     *
     * @param  list<array{account: string, amount: int, contact?: string}>  $lines
     * @return list<LineInput>
     */
    protected function larkspurLines(array $lines): array
    {
        return array_map(fn (array $line): LineInput => new LineInput(
            $this->accountIds[$line['account']] ?? $line['account'],
            $line['amount'],
            isset($line['contact']) ? $this->contactIds[$line['contact']] : null,
        ), $lines);
    }

    /**
     * Draft lines as JournalDrafts takes them.
     *
     * @param  list<array{account: string, amount: int, contact?: string}>  $lines
     * @return list<array{account_id: int, amount_minor: int, contact_id: int|null}>
     */
    protected function larkspurDraftLines(array $lines): array
    {
        return array_map(fn (array $line): array => [
            'account_id' => $this->accountIds[$line['account']],
            'amount_minor' => $line['amount'],
            'contact_id' => isset($line['contact']) ? $this->contactIds[$line['contact']] : null,
        ], $lines);
    }

    /**
     * Post one of the fixture's entries through the service a person would use.
     *
     * @param  array<string, mixed>  $entry  an entry of year.json
     * @param  array<string, int>  $entryIds  entry key => id, of the entries posted so far
     */
    protected function postLarkspurEntry(array $entry, array $entryIds): LedgerEntry
    {
        return match ($entry['kind']) {
            'opening' => app(OpeningBalances::class)->enter($entry['date'], $this->larkspurLines($entry['lines']), $entry['memo']),
            'journal' => $this->postThroughADraft($entry),
            'reversal' => app(Reversal::class)->reverse($entryIds[$entry['reverses']], $entry['date'], $entry['memo']),
        };
    }

    /** @param array<string, mixed> $entry */
    private function postThroughADraft(array $entry): LedgerEntry
    {
        $drafts = app(JournalDrafts::class);
        $draft = $drafts->create($entry['date'], $entry['memo'], $this->larkspurDraftLines($entry['lines']));

        // The fixture's sources: drafts are made 1, 2, 3 ... in the order their entries post.
        if ($draft->id !== $entry['source']['id']) {
            throw new \LogicException("The draft for {$entry['key']} is {$draft->id}, not {$entry['source']['id']}.");
        }

        return $drafts->post($draft);
    }

    /**
     * Try one of the fixture's sixteen attempts. Returns the refusal, or, for a
     * repeated source event, the entry it returned.
     *
     * @param  array<string, mixed>  $attempt  a case of year.json's not_posted
     * @param  array<string, int>  $entryIds
     * @param  array<string, array<string, mixed>>  $entriesByKey
     */
    protected function attemptLarkspurCase(array $attempt, array $entryIds, array $entriesByKey, int $index): Refused|LedgerEntry
    {
        try {
            $result = match ($attempt['action']) {
                // Straight to the posting interface, as a document would, so no draft is made and the drafts' ids stay as the fixture numbers them.
                'post' => app(Posting::class)->post(new EntryInput(new Source('fixture_attempt', $index, 'posted'), $attempt['date'], $attempt['memo'], 'journal', $this->larkspurLines($attempt['lines']))),
                'reverse' => app(Reversal::class)->reverse($entryIds[$attempt['reverses']], $attempt['date']),
                // The same source event sent again, as a double click or a retried request would.
                'repost' => app(Posting::class)->post(new EntryInput(
                    new Source($entriesByKey[$attempt['source_of']]['source']['type'], $entriesByKey[$attempt['source_of']]['source']['id'], $entriesByKey[$attempt['source_of']]['source']['event']),
                    $entriesByKey[$attempt['source_of']]['date'],
                    $entriesByKey[$attempt['source_of']]['memo'],
                    'journal',
                    $this->larkspurLines($entriesByKey[$attempt['source_of']]['lines']),
                )),
                'close' => app(Lock::class)->close($attempt['closed_through']),
                'reopen' => app(Lock::class)->reopen($attempt['closed_through'], $attempt['reason']),
            };
        } catch (Refused $refused) {
            return $refused;
        }

        return $result instanceof LedgerEntry ? $result : throw new \LogicException("The attempt {$attempt['key']} was not refused.");
    }

    /**
     * Make one of the fixture's lock changes.
     *
     * @param  array<string, mixed>  $change  a lock change of year.json
     */
    protected function makeLarkspurLockChange(array $change): LockChange
    {
        return match ($change['kind']) {
            'close' => app(Lock::class)->close($change['closed_through']),
            'year_close' => app(YearClose::class)->close($change['fiscal_year']),
            'reopen' => app(Lock::class)->reopen($change['closed_through'], $change['reason']),
        };
    }
}
