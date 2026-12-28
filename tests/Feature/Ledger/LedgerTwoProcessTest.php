<?php

namespace Tests\Feature\Ledger;

use App\Journal\JournalDrafts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\LedgerEntry;
use App\Opening\OpeningBalances;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksLedgerInvariants;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two writers that are two processes (see Tests\Support\StartsASecondWriter),
 * on MySQL and MariaDB: the first works inside an open transaction here; the
 * second, a PHP process of its own, does its one thing through the same
 * service, waits for the first, and goes on when the first commits. Unlike
 * LedgerConcurrencyTest's second connection, it is not cut off after a
 * second, so these show what a waiting request does next.
 *
 * Covered: a posting behind a posting (the next number); a reversal behind a
 * posting, which reads the entry it reverses before it waits for the
 * ledger's lock; the same reversal from both (one reversal); a different
 * reversal of the same entry (refused, already reversed); a reversal dated in a
 * month the first writer is closing (refused, closed books); and one draft with
 * "Reverse on" posted from both (one entry and one reversal), or posted beside a
 * close of its entry's month (neither).
 *
 * And two writers that could each wait for the other: a journal entry, a
 * reversal, the opening entry and its correction, each beside a document of a
 * contact its lines name; and a close beside a correction.
 *
 * The first test runs on every engine and only proves the second process
 * starts and answers. The rest need a server and skip on SQLite.
 */
class LedgerTwoProcessTest extends TestCase
{
    use ChecksLedgerInvariants;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;
    use StartsASecondWriter;

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /** The fixture's chart and opening entry (which takes no journal number), with the owner signed in. */
    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-01');
        $opening = self::larkspurYear()['entries'][0];
        app(OpeningBalances::class)->enter($opening['date'], $this->larkspurLines($opening['lines']), $opening['memo']);
    }

    /** @return list<array{0: int, 1: int, 2: int|null}> */
    private function rentLines(): array
    {
        return [
            [$this->accountIds['6010'], 85000, $this->contactIds['cedar']],
            [$this->accountIds['1010'], -85000, null],
        ];
    }

    private function rent(int $source, string $date = '2026-01-15'): LedgerEntry
    {
        return app(Posting::class)->post(new EntryInput(
            new Source('two_process', $source, 'posted'),
            $date,
            'Workshop rent',
            'journal',
            array_map(static fn (array $line): LineInput => new LineInput($line[0], $line[1], $line[2]), $this->rentLines()),
        ));
    }

    public function test_the_second_writer_starts_and_answers(): void
    {
        $process = $this->startTheSecondWriter(['do' => 'ping', 'user' => null]);
        $answer = $this->theSecondWritersAnswer($process);

        $this->assertTrue($answer['ok'], json_encode($answer));
        $this->assertSame(DB::connection()->getDriverName(), $answer['result']['engine']);
        $this->assertNotSame('ON', $answer['result']['snapshot_isolation'], 'on MariaDB the second process turned the setting off for itself too (see LockingReads)');
        $this->assertSame(0, $answer['transaction_level']);
    }

    public function test_a_posting_from_a_second_process_waits_and_takes_the_next_number(): void
    {
        $this->books();
        $this->stepOn('2026-01-15');

        DB::beginTransaction();
        $first = $this->rent(1);
        $this->assertSame('J-0001', $first->number);

        $answer = $this->answerAfterCommitting([
            'do' => 'post', 'source_type' => 'two_process', 'source' => 2, 'date' => '2026-01-15', 'memo' => 'Workshop rent', 'lines' => $this->rentLines(),
        ]);

        $second = $this->assertTheSecondWriterWentThrough($answer, 'a posting behind a posting');
        $this->assertSame(['J-0002', true], [$second['number'], $second['created']]);
        $this->assertSame(3, LedgerEntry::query()->count());
        $this->assertSame(3, (int) DB::table('sequences')->where('key', 'journal')->value('next_number'));
        $this->assertTheLedgerInvariantsHold(['2026-01-31']);
    }

    public function test_a_reversal_from_a_second_process_goes_through_after_an_open_posting(): void
    {
        $this->books();
        $this->stepOn('2026-01-15');
        $rent = $this->rent(1);
        $this->stepOn('2026-01-16');

        // The first writer posts and holds the ledger. The second reads the entry it
        // reverses, then waits for the ledger, whose row the first has changed by then.
        DB::beginTransaction();
        $this->assertSame('J-0002', $this->rent(2, '2026-01-16')->number);

        $answer = $this->answerAfterCommitting(['do' => 'reverse', 'entry' => $rent->id, 'date' => '2026-01-16']);

        $reversal = $this->assertTheSecondWriterWentThrough($answer, 'a reversal behind a posting');
        $this->assertSame(['J-0003', 'reversal', true], [$reversal['number'], $reversal['kind'], $reversal['created']]);
        $this->assertSame($rent->id, (int) LedgerEntry::query()->whereKey($reversal['id'])->value('reverses_entry_id'));
        $this->assertSame(4, LedgerEntry::query()->count());
        $this->assertSame(4, (int) DB::table('sequences')->where('key', 'journal')->value('next_number'), 'no number lost or taken twice');
        $this->assertTheLedgerInvariantsHold(['2026-01-31']);
    }

    public function test_the_same_reversal_from_two_processes_is_posted_once(): void
    {
        $this->books();
        $this->stepOn('2026-01-15');
        $rent = $this->rent(1);
        $this->stepOn('2026-01-16');

        DB::beginTransaction();
        $first = app(Reversal::class)->reverse($rent->id, '2026-01-16');
        $this->assertSame('J-0002', $first->number);

        $answer = $this->answerAfterCommitting(['do' => 'reverse', 'entry' => $rent->id, 'date' => '2026-01-16']);

        $again = $this->assertTheSecondWriterWentThrough($answer, 'the same reversal');
        $this->assertSame([$first->id, 'J-0002', false], [$again['id'], $again['number'], $again['created']]);
        $this->assertSame(1, LedgerEntry::query()->where('reverses_entry_id', $rent->id)->count());
        $this->assertSame(3, (int) DB::table('sequences')->where('key', 'journal')->value('next_number'), 'no number taken by the second');
        $this->assertTheLedgerInvariantsHold(['2026-01-31']);
    }

    public function test_a_different_reversal_from_a_second_process_is_refused_as_already_reversed(): void
    {
        $this->books();
        $this->stepOn('2026-01-15');
        $rent = $this->rent(1);
        $this->stepOn('2026-01-17');

        DB::beginTransaction();
        app(Reversal::class)->reverse($rent->id, '2026-01-16');

        $answer = $this->answerAfterCommitting(['do' => 'reverse', 'entry' => $rent->id, 'date' => '2026-01-17', 'memo' => 'Entered twice']);

        $this->assertTheSecondWriterWasRefused([Reasons::ALREADY_REVERSED], $answer, 'a different reversal of the same entry');
        $this->assertSame(1, LedgerEntry::query()->where('reverses_entry_id', $rent->id)->count());
        $this->assertSame(3, (int) DB::table('sequences')->where('key', 'journal')->value('next_number'), 'no number taken by the second');
        $this->assertTheLedgerInvariantsHold(['2026-01-31']);
    }

    public function test_a_reversal_from_a_second_process_waits_for_a_close_and_is_refused_when_the_close_covers_its_date(): void
    {
        $this->books();
        $this->stepOn('2026-01-15');
        $rent = $this->rent(1);
        $this->stepOn('2026-02-03');

        // The close writes a new row the second has not seen when it began.
        DB::beginTransaction();
        app(Lock::class)->close('2026-01-31');

        $answer = $this->answerAfterCommitting(['do' => 'reverse', 'entry' => $rent->id, 'date' => '2026-01-20']);

        $this->assertTheSecondWriterWasRefused([Reasons::DATE_IN_CLOSED_BOOKS], $answer, 'a reversal dated in the month being closed');
        $this->assertSame(0, LedgerEntry::query()->where('reverses_entry_id', $rent->id)->count());
        $this->assertSame(2, LedgerEntry::query()->count(), 'the opening entry and the rent');
        $this->assertTheLedgerInvariantsHold(['2026-01-31', '2026-02-03']);
    }

    /** The rent of January as a draft that is turned around on February 1. */
    private function draftToReverse(): int
    {
        return app(JournalDrafts::class)->create('2026-01-31', 'Workshop rent', array_map(
            static fn (array $line): array => ['account_id' => $line[0], 'amount_minor' => $line[1], 'contact_id' => $line[2]], $this->rentLines(),
        ), null, '2026-02-01')->id;
    }

    public function test_one_draft_with_a_date_to_reverse_on_posted_from_two_processes_gives_one_pair(): void
    {
        $this->books();
        $this->stepOn('2026-01-31');
        $draft = $this->draftToReverse();

        DB::beginTransaction();
        $first = app(JournalDrafts::class)->post($draft);
        $this->assertSame(['J-0001', 'J-0002'], [$first->number, $first->reversedBy->number]);

        $answer = $this->answerAfterCommitting(['do' => 'post_draft', 'draft' => $draft]);

        $again = $this->assertTheSecondWriterWentThrough($answer, 'the same draft posted again');
        $this->assertSame([$first->id, 'J-0001', false, 'J-0002'], [$again['id'], $again['number'], $again['created'], $again['reversed_by']]);
        $this->assertSame(3, LedgerEntry::query()->count(), 'the opening entry and the pair');
        $this->assertSame(3, (int) DB::table('sequences')->where('key', 'journal')->value('next_number'), 'no number taken by the second');
        $this->assertTheLedgerInvariantsHold(['2026-01-31', '2026-02-01']);
    }

    public function test_a_draft_with_a_date_to_reverse_on_posts_neither_entry_behind_a_close_of_the_first_ones_month(): void
    {
        $this->books();
        $this->stepOn('2026-02-03');
        $draft = $this->draftToReverse();

        DB::beginTransaction();
        app(Lock::class)->close('2026-01-31');

        $answer = $this->answerAfterCommitting(['do' => 'post_draft', 'draft' => $draft]);

        $this->assertTheSecondWriterWasRefused([Reasons::DATE_IN_CLOSED_BOOKS], $answer, 'an entry dated in the month being closed');
        $this->assertSame(1, LedgerEntry::query()->count(), 'the opening entry');
        $this->assertTheLedgerInvariantsHold(['2026-01-31', '2026-02-03']);
    }

    public function test_an_entry_and_its_reversal_posted_together_go_through_beside_a_document_of_the_same_contact(): void
    {
        $this->books();
        $this->stepOn('2026-01-31');
        $draft = $this->draftToReverse();

        $this->assertBothGoThrough('a pair beside a refund from the same vendor', 'cedar', fn () => app(JournalDrafts::class)->post($draft));
    }

    /** @return array<string, mixed> a vendor's refund of $50.00 with no entry of its own yet: it holds the vendor's row, then waits for the ledger */
    private function vendorOrder(string $vendor): array
    {
        return ['do' => 'vendor_refund', 'key' => md5('second'), 'fields' => [
            'expense_date' => '2026-01-16', 'contact_id' => $this->contactIds[$vendor], 'account_id' => $this->accountIds['2010'], 'amount_minor' => 5000,
            'method' => 'card', 'reference' => null, 'memo' => null, 'lines' => [['account_id' => $this->accountIds['5010'], 'amount_minor' => 5000, 'memo' => null]],
        ]];
    }

    /**
     * The first writer has the ledger, and the second then asks for a contact
     * the first's lines name. Both go through (Posting::hold()).
     *
     * @param  Closure(): LedgerEntry  $write
     */
    private function assertBothGoThrough(string $what, string $vendor, Closure $write): void
    {
        $entries = LedgerEntry::query()->count();
        [$first, $answer] = $this->answerAtTheLedger($this->vendorOrder($vendor), $write, $what);

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, $what)['created']);
        $this->assertGreaterThanOrEqual($entries + 2, LedgerEntry::query()->count());
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_journal_entry_goes_through_beside_a_document_of_the_same_contact(): void
    {
        $this->books();
        $this->stepOn('2026-01-16');
        $draft = app(JournalDrafts::class)->create('2026-01-16', 'Workshop rent', array_map(
            static fn (array $line): array => ['account_id' => $line[0], 'amount_minor' => $line[1], 'contact_id' => $line[2]], $this->rentLines(),
        ));

        $this->assertBothGoThrough('a journal entry beside a refund from the same vendor', 'cedar', fn () => app(JournalDrafts::class)->post($draft));
    }

    public function test_a_reversal_goes_through_beside_a_document_of_the_same_contact(): void
    {
        $this->books();
        $this->stepOn('2026-01-15');
        $rent = $this->rent(1);
        $this->stepOn('2026-01-16');

        $this->assertBothGoThrough('a reversal beside a refund from the same vendor', 'cedar', fn () => app(Reversal::class)->reverse($rent->id, '2026-01-16'));
    }

    public function test_the_opening_entry_goes_through_beside_a_document_of_a_contact_it_names(): void
    {
        $this->requireMysqlFamily();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-16');
        // The ledger's row is there already, as it is once anything has posted: this is not a test of the first use of it.
        DB::transaction(static fn () => app(Numbering::class)->holdLedger());
        $opening = self::larkspurYear()['entries'][0];

        $this->assertBothGoThrough('the opening entry beside a refund from a vendor it names', 'keyline', fn () => app(OpeningBalances::class)->enter($opening['date'], $this->larkspurLines($opening['lines'])));
    }

    /** @return list<LineInput> the opening entry's lines, with the bill owed to another vendor */
    private function correctedLines(): array
    {
        return $this->larkspurLines(array_map(
            static fn (array $line): array => $line['account'] === '2100' ? ['contact' => 'cedar'] + $line : $line,
            self::larkspurYear()['entries'][0]['lines'],
        ));
    }

    public function test_a_correction_of_the_opening_entry_goes_through_beside_a_document_of_a_contact_only_the_new_lines_name(): void
    {
        $this->books();
        $this->stepOn('2026-01-16');

        $this->assertBothGoThrough('a correction beside a refund from a vendor it names', 'cedar', fn () => app(OpeningBalances::class)->correct('2026-01-01', $this->correctedLines()));
    }

    public function test_a_close_goes_through_beside_a_correction_of_the_opening_entry_which_is_then_refused(): void
    {
        $this->books();
        $this->stepOn('2026-02-03');
        $order = ['do' => 'correct_opening', 'date' => '2026-01-01', 'lines' => array_map(
            static fn (LineInput $line): array => [$line->account, $line->amountMinor, $line->contactId], $this->correctedLines(),
        )];

        // The correction must not read the lock date before it waits: the close writes the row after the one it would read.
        [$close, $answer] = $this->answerAtTheLedger($order, fn () => app(Lock::class)->close('2026-01-31'), 'a close beside a correction');

        $this->assertTrue($close->wasRecentlyCreated);
        $this->assertTheSecondWriterWasRefused([Reasons::OPENING_ENTRY_LOCKED], $answer, 'a correction behind the close of its month');
        $this->assertSame(1, LedgerEntry::query()->count());
    }
}
