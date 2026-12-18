<?php

namespace Tests\Feature\Ledger;

use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Sequences;
use App\Ledger\Source;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The numbering service (F12): public, gapless and never reused per
 * sequence, optionally restarting each fiscal year, a number taken inside a
 * transaction going back if it is rolled back. Two posts at once on MySQL and
 * MariaDB wait for each other on the sequence's row; that test needs a
 * server and is skipped on SQLite, which lets one writer in at a time.
 */
class NumberingTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    public function test_numbers_are_gapless_per_sequence_and_a_rolled_back_number_is_given_again(): void
    {
        $numbering = app(Numbering::class);

        $this->assertSame('J-0001', $numbering->peek('journal'));
        $this->assertSame('J-0001', $numbering->next('journal'));
        $this->assertSame('OB-0001', $numbering->next('opening'));
        $this->assertSame('J-0002', $numbering->next('journal'));

        DB::beginTransaction();
        $this->assertSame('J-0003', $numbering->next('journal'));
        $this->assertSame(1, DB::transactionLevel(), 'a number taken inside the caller\'s transaction does not commit it');
        DB::rollBack();

        $this->assertSame('J-0003', $numbering->peek('journal'));
        $this->assertSame('J-0003', $numbering->next('journal'));
        $this->assertSame(1, DB::table('sequences')->where('key', 'journal')->count());
    }

    public function test_a_document_numbers_itself_from_its_own_sequence_restarting_each_fiscal_year(): void
    {
        app(Sequences::class)->define('invoice', 'INV-', 4, true);
        $numbering = app(Numbering::class);

        $this->assertSame('INV-2026-0001', $numbering->next('invoice', '2026-03-02'));
        $this->assertSame('INV-2026-0002', $numbering->next('invoice', '2026-12-31'));
        $this->assertSame('INV-2027-0001', $numbering->next('invoice', '2027-01-01'));
        $this->assertSame('INV-2026-0003', $numbering->next('invoice', '2026-11-30'));
        $this->assertSame([[2026, 4], [2027, 2]], DB::table('sequences')->where('key', 'invoice')->orderBy('year')->get()->map(static fn (object $row): array => [(int) $row->year, (int) $row->next_number])->all());

        $this->expectException(\InvalidArgumentException::class);
        $numbering->next('not_defined');
    }

    public function test_the_journal_sequence_never_restarts_because_its_row_is_the_ledgers_lock(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(Sequences::class)->define('journal', 'J-', 4, true);
    }

    public function test_two_posts_at_once_wait_for_each_other_and_take_the_next_numbers(): void
    {
        $this->requireMysqlFamily();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-02');

        // A second connection to the same database, as a second request would have.
        $default = DB::getDefaultConnection();
        config(['database.connections.second_writer' => config("database.connections.{$default}")]);
        $second = DB::connection('second_writer');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');

        $entry = fn (int $draft): EntryInput => new EntryInput(new Source('journal_draft', $draft, 'posted'), '2026-01-02', 'Rent', 'journal', [
            new LineInput($this->accountIds['6010'], 85000, $this->contactIds['cedar']),
            new LineInput($this->accountIds['1010'], -85000),
        ]);

        // The first post holds the ledger's lock inside its open transaction.
        DB::beginTransaction();
        $this->assertSame('J-0001', app(Posting::class)->post($entry(1))->number);

        // The second writer cannot take the journal sequence's row until the first commits.
        try {
            $second->transaction(static fn () => $second->table('sequences')->where('key', 'journal')->where('year', 0)->lockForUpdate()->first());
            $this->fail('The second writer must wait for the first.');
        } catch (QueryException $waited) {
            $this->assertStringContainsStringIgnoringCase('lock wait timeout', $waited->getMessage());
        }

        DB::commit();

        // Now the second writer posts, and takes the next number.
        DB::setDefaultConnection('second_writer');

        try {
            $this->assertSame('J-0002', app(Posting::class)->post($entry(2))->number);
        } finally {
            DB::setDefaultConnection($default);
        }

        $this->assertSame(['J-0001', 'J-0002'], DB::table('ledger_entries')->orderBy('id')->pluck('number')->all());
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }
}
