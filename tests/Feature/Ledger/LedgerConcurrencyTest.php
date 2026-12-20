<?php

namespace Tests\Feature\Ledger;

use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Sequences;
use App\Ledger\Source;
use App\Models\LedgerEntry;
use App\Opening\OpeningBalances;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksLedgerInvariants;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * Two writers at once, where the engine allows it (MySQL and MariaDB; SQLite
 * lets one writer in at a time, so every test here is skipped on it). The
 * first writer works inside an open transaction on the default connection; a
 * second connection to the same database, as a second request would have,
 * tries the same thing and must wait (its lock wait is cut to one second, so
 * the wait shows as "lock wait timeout" and its transaction is rolled back);
 * once the first commits or rolls back, the second goes ahead and sees what
 * the first did.
 *
 * Covered: the same source event posted twice at once (one entry); two
 * closes at once; a posting waiting for a close that covers its date; two
 * reversals of one entry at once; numbering under contention (no gap when the
 * first rolls back, no repeat when it commits); and the guard pack's
 * triggers refusing an UPDATE and a DELETE from the query builder while the
 * services still post, reverse and close. Two posts at once taking the next
 * numbers is NumberingTest's; raw UPDATE and DELETE statements against the
 * pack are LedgerGuardPackTest's.
 *
 * These have not been run in the session that wrote them (no server there).
 */
class LedgerConcurrencyTest extends TestCase
{
    use ChecksLedgerInvariants;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    private const SECOND = 'second_writer';

    /** The fixture's chart and opening entry, the owner signed in, and a second connection. */
    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-01');
        $opening = self::larkspurYear()['entries'][0];
        app(OpeningBalances::class)->enter($opening['date'], $this->larkspurLines($opening['lines']), $opening['memo']);

        $default = DB::getDefaultConnection();
        config(['database.connections.'.self::SECOND => config("database.connections.{$default}")]);
        DB::purge(self::SECOND);
        DB::connection(self::SECOND)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::purge(self::SECOND);
        parent::tearDown();
    }

    /** Run something as the second writer (the services use the default connection). */
    private function asTheSecondWriter(\Closure $do): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND);

        try {
            return $do();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    /** The second writer must wait for the first, and writes nothing. */
    private function assertTheSecondWriterWaits(\Closure $do, string $what): void
    {
        try {
            $this->asTheSecondWriter($do);
            $this->fail("{$what}: the second writer must wait for the first.");
        } catch (\PDOException $waited) {
            // A QueryException, or Laravel's DeadlockException when the wait ended inside a
            // transaction within a transaction (a reversal posts inside its own): both are these.
            $this->assertStringContainsStringIgnoringCase('lock wait timeout', $waited->getMessage(), $what);
        }

        $this->assertSame(0, DB::connection(self::SECOND)->transactionLevel(), "{$what}: the second writer's transaction was rolled back");
    }

    private function rent(int $source, string $date = '2026-01-15'): EntryInput
    {
        return new EntryInput(new Source('concurrency', $source, 'posted'), $date, 'Workshop rent', 'journal', [
            new LineInput($this->accountIds['6010'], 85000, $this->contactIds['cedar']),
            new LineInput($this->accountIds['1010'], -85000),
        ]);
    }

    public function test_the_same_source_event_posted_twice_at_once_posts_one_entry(): void
    {
        $this->books();
        $this->stepOn('2026-01-15');
        app(Posting::class)->post($this->rent(1));

        DB::beginTransaction();
        $first = app(Posting::class)->post($this->rent(2));
        $this->assertSame('J-0002', $first->number);
        $this->assertTheSecondWriterWaits(fn () => app(Posting::class)->post($this->rent(2)), 'the same source event');
        DB::commit();

        $again = $this->asTheSecondWriter(fn () => app(Posting::class)->post($this->rent(2)));
        $this->assertSame($first->id, $again->id);
        $this->assertSame(3, LedgerEntry::query()->count());
        $this->assertSame(3, (int) DB::table('sequences')->where('key', 'journal')->value('next_number'), 'no number taken by the second');
        $this->assertTheLedgerInvariantsHold(['2026-01-31']);
    }

    public function test_two_closes_at_once_close_once(): void
    {
        $this->books();
        $this->stepOn('2026-02-03');

        DB::beginTransaction();
        app(Lock::class)->close('2026-01-31');
        $this->assertTheSecondWriterWaits(static fn () => app(Lock::class)->close('2026-01-31'), 'a second close');
        DB::commit();

        try {
            $this->asTheSecondWriter(static fn () => app(Lock::class)->close('2026-01-31'));
            $this->fail('The second close sees the first and is refused.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::NOT_LATER_THAN_LOCK], $refused->reasons());
        }

        $this->assertSame(1, DB::table('lock_changes')->count());
        $this->assertSame(1, DB::table('activity_history')->where('subject_type', 'lock_change')->count());
    }

    public function test_a_posting_waits_for_a_close_and_is_refused_when_the_close_covers_its_date(): void
    {
        $this->books();
        $this->stepOn('2026-02-03');

        DB::beginTransaction();
        app(Lock::class)->close('2026-01-31');
        $this->assertTheSecondWriterWaits(fn () => app(Posting::class)->post($this->rent(1, '2026-01-20')), 'a posting dated in the month being closed');
        DB::commit();

        try {
            $this->asTheSecondWriter(fn () => app(Posting::class)->post($this->rent(1, '2026-01-20')));
            $this->fail('The posting sees the close and is refused.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS], $refused->reasons());
        }

        $this->assertSame(1, LedgerEntry::query()->count(), 'only the opening entry');
        $this->assertTheLedgerInvariantsHold(['2026-01-31', '2026-02-03']);
    }

    public function test_two_reversals_of_one_entry_at_once_give_one_reversal(): void
    {
        $this->books();
        $this->stepOn('2026-01-15');
        $entry = app(Posting::class)->post($this->rent(1));
        $this->stepOn('2026-01-20');

        DB::beginTransaction();
        $reversal = app(Reversal::class)->reverse($entry, '2026-01-20', 'A mistake');
        $this->assertTheSecondWriterWaits(static fn () => app(Reversal::class)->reverse($entry->id, '2026-01-21', 'Another mistake'), 'a second reversal');
        DB::commit();

        try {
            $this->asTheSecondWriter(static fn () => app(Reversal::class)->reverse($entry->id, '2026-01-21', 'Another mistake'));
            $this->fail('A different second reversal is refused.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::ALREADY_REVERSED], $refused->reasons());
            $this->assertSame($reversal->id, $refused->existing()?->id);
        }

        // The same reversal sent again (a retried request) gives the first.
        $this->assertSame($reversal->id, $this->asTheSecondWriter(static fn () => app(Reversal::class)->reverse($entry->id, '2026-01-20', 'A mistake'))->id);
        $this->assertSame(1, LedgerEntry::query()->where('reverses_entry_id', $entry->id)->count());
        $this->assertTheLedgerInvariantsHold(['2026-01-31']);
    }

    public function test_numbering_under_contention_leaves_no_gap_and_no_repeat(): void
    {
        $this->books();
        $this->stepOn('2026-03-02');
        app(Sequences::class)->define('concurrency_invoice', 'CI-', 4, true);
        $this->assertSame('CI-2026-0001', app(Numbering::class)->next('concurrency_invoice', '2026-03-02'));

        // The first taker rolls back: its number goes back, and the second gets it.
        DB::beginTransaction();
        $this->assertSame('CI-2026-0002', app(Numbering::class)->next('concurrency_invoice', '2026-03-02'));
        $this->assertTheSecondWriterWaits(static fn () => app(Numbering::class)->next('concurrency_invoice', '2026-03-02'), 'a second taker while the first is open');
        DB::rollBack();
        $this->assertSame('CI-2026-0002', $this->asTheSecondWriter(static fn () => app(Numbering::class)->next('concurrency_invoice', '2026-03-02')));

        // The first taker commits: the second gets the next one.
        DB::beginTransaction();
        $this->assertSame('CI-2026-0003', app(Numbering::class)->next('concurrency_invoice', '2026-03-02'));
        $this->assertTheSecondWriterWaits(static fn () => app(Numbering::class)->next('concurrency_invoice', '2026-03-02'), 'a second taker while the first is open');
        DB::commit();
        $this->assertSame('CI-2026-0004', $this->asTheSecondWriter(static fn () => app(Numbering::class)->next('concurrency_invoice', '2026-03-02')));

        $this->assertSame(5, (int) DB::table('sequences')->where('key', 'concurrency_invoice')->where('year', 2026)->value('next_number'));
    }

    public function test_with_the_guard_pack_the_services_still_write_and_an_update_or_delete_is_refused(): void
    {
        $this->books();
        [$exit, $output] = $this->artisanRun('anvil:guards:apply');
        $this->assertSame(0, $exit, $output);

        // The services only insert: posting, reversing and closing work with the pack in place.
        $this->stepOn('2026-01-15');
        $entry = app(Posting::class)->post($this->rent(1));
        $this->stepOn('2026-01-20');
        app(Reversal::class)->reverse($entry, '2026-01-20');
        $this->stepOn('2026-02-03');
        app(Lock::class)->close('2026-01-31');
        $before = $this->ledgerSnapshot();

        $refused = [
            'an update from the query builder' => static fn () => DB::table('ledger_entries')->where('id', $entry->id)->update(['memo' => 'Changed']),
            'a delete from the query builder' => static fn () => DB::table('ledger_lines')->where('entry_id', $entry->id)->delete(),
            'an update of every line' => static fn () => DB::table('ledger_lines')->update(['memo' => 'Changed']),
            'an update through the model\'s query' => static fn () => LedgerEntry::query()->whereKey($entry->id)->toBase()->update(['memo' => 'Changed']),
            'a delete of every entry' => static fn () => DB::table('ledger_entries')->delete(),
        ];

        foreach ($refused as $what => $write) {
            try {
                // ledger-write-ok: a test proves the guard pack refuses it
                $write();
                $this->fail("{$what} must be refused by the guard pack.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('insert-only', $e->getMessage(), $what);
            }
        }

        $this->assertNothingWritten($before, 'the guard pack refused every change');
        $this->assertTheLedgerInvariantsHold(['2026-01-31', '2026-02-03']);
    }
}
