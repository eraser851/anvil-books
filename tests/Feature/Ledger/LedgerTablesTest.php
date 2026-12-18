<?php

namespace Tests\Feature\Ledger;

use Anvil\Core\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The ledger's tables (the framework plan's section K) on whichever engine
 * ANVIL_TEST_DB selects: they hold the whole fixture year, their sums come
 * back exact through brick/math, and their keys refuse what the plan says the
 * database refuses (a number used twice, a source event posted twice, a second
 * reversal, a code or a role used twice, a delete of anything a line names).
 */
class LedgerTablesTest extends TestCase
{
    use RunsOnEngines;
    use WritesTheLarkspurLedger;

    public function test_the_whole_fixture_year_fits_the_tables(): void
    {
        $counts = $this->writeTheLarkspurLedger();
        $expected = self::larkspurExpected();

        $this->assertSame(count($expected['entries']), $counts['ledger_entries']);
        $this->assertSame(112, DB::table('ledger_entries')->count());
        $this->assertSame(array_sum(array_map(static fn (array $entry): int => count($entry['lines']), $expected['entries'])), DB::table('ledger_lines')->count());
        $this->assertSame(33, DB::table('ledger_accounts')->count());
        $this->assertSame(10, DB::table('contacts')->count());
        $this->assertSame(6, DB::table('lock_changes')->count());

        // Read back as written: the numbers in order, the reversals linked.
        $this->assertSame(
            array_column($expected['entries'], 'number'),
            DB::table('ledger_entries')->orderBy('id')->pluck('number')->all()
        );
        $this->assertSame(3, DB::table('ledger_entries')->whereNotNull('reverses_entry_id')->count());
        $this->assertSame(['J-', 'OB-'], DB::table('sequences')->orderBy('prefix')->pluck('prefix')->all());
    }

    public function test_every_entry_balances_and_the_ledger_sums_to_zero_read_exactly(): void
    {
        $this->writeTheLarkspurLedger();

        // SQLite returns a SUM as an integer, MySQL and MariaDB as a decimal string: both go through Money.
        $sums = DB::table('ledger_lines')
            ->select('entry_id', DB::raw('SUM(amount_minor) AS total'), DB::raw('COUNT(*) AS line_count'))
            ->groupBy('entry_id')
            ->get();

        $this->assertCount(112, $sums);

        foreach ($sums as $sum) {
            $this->assertTrue(Money::ofMinor($sum->total)->isZero(), "entry {$sum->entry_id} does not balance");
            $this->assertGreaterThanOrEqual(2, (int) $sum->line_count);
        }

        $this->assertTrue(Money::ofMinor(DB::table('ledger_lines')->sum('amount_minor'))->isZero());

        // Debits alone, to the cent, as the fixture worked them out.
        $debits = DB::table('ledger_lines')->where('amount_minor', '>', 0)->sum('amount_minor');
        $this->assertSame(
            array_sum(array_column(self::larkspurExpected()['entries'], 'debits')),
            Money::ofMinor($debits)->minor()
        );

        // Every line carries its entry's date.
        $this->assertSame(0, DB::table('ledger_lines')
            ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
            ->whereColumn('ledger_lines.entry_date', '!=', 'ledger_entries.entry_date')
            ->count());
    }

    public function test_a_number_is_used_once(): void
    {
        $this->anEntry('J-0001', 'journal_draft', 1, 'posted');

        $this->assertRefused(fn () => $this->anEntry('J-0001', 'journal_draft', 2, 'posted'));
    }

    public function test_the_same_source_event_posts_once(): void
    {
        $this->anEntry('J-0001', 'journal_draft', 7, 'posted');

        $this->assertRefused(fn () => $this->anEntry('J-0002', 'journal_draft', 7, 'posted'));

        // Another event of the same source, or another source, is a new entry.
        $this->anEntry('J-0002', 'journal_draft', 7, 'voided');
        $this->anEntry('J-0003', 'journal_draft', 8, 'posted');
        $this->anEntry('J-0004', 'invoice', 7, 'posted');
        $this->assertSame(4, DB::table('ledger_entries')->count());
    }

    public function test_an_entry_is_reversed_at_most_once(): void
    {
        $original = $this->anEntry('J-0001', 'journal_draft', 1, 'posted');
        $this->anEntry('J-0002', 'ledger_entry', $original, 'reversed', $original);

        $this->assertRefused(fn () => $this->anEntry('J-0003', 'ledger_entry', $original, 'reversed_again', $original));

        // Entries that reverse nothing are many.
        $this->anEntry('J-0004', 'journal_draft', 2, 'posted');
        $this->assertSame(2, DB::table('ledger_entries')->whereNull('reverses_entry_id')->count());
    }

    public function test_a_line_number_is_used_once_in_an_entry(): void
    {
        $this->writeTheLarkspurLedger();

        $this->assertRefused(fn () => DB::table('ledger_lines')->insert(['entry_id' => 2, 'line_no' => 1, 'account_id' => 1, 'amount_minor' => 5, 'contact_id' => null, 'memo' => null, 'entry_date' => '2026-01-02']));
    }

    public function test_an_account_code_and_a_role_are_used_once(): void
    {
        $this->writeTheLarkspurLedger();

        $this->assertRefused(fn () => $this->anAccount('1010', null));
        $this->assertRefused(fn () => $this->anAccount('1011', 'receivables'));

        // Many accounts have no role.
        $this->anAccount('1011', null);
        $this->anAccount('1012', null);
        $this->assertSame(35, DB::table('ledger_accounts')->count());
    }

    public function test_a_sequence_has_one_row_per_year(): void
    {
        $row = ['key' => 'invoice', 'prefix' => 'INV-', 'next_number' => 1, 'padding' => 4, 'yearly' => true];

        DB::table('sequences')->insert($row + ['year' => 2026]);
        DB::table('sequences')->insert($row + ['year' => 2027]);

        $this->assertRefused(fn () => DB::table('sequences')->insert($row + ['year' => 2026]));
    }

    public function test_nothing_a_line_names_can_be_deleted(): void
    {
        $this->writeTheLarkspurLedger();

        // The foreign keys refuse on every engine, guard pack or not.
        $this->assertRefused(fn () => DB::table('ledger_accounts')->where('code', '1010')->delete());
        $this->assertRefused(fn () => DB::table('contacts')->where('id', 1)->delete());
        $this->assertRefused(fn () => DB::table('ledger_entries')->where('id', 2)->delete());

        // A reversed entry is named by its reversal.
        $reversed = DB::table('ledger_entries')->whereNotNull('reverses_entry_id')->value('reverses_entry_id');
        $this->assertRefused(fn () => DB::table('ledger_entries')->where('id', $reversed)->delete());

        // An account that nothing names can go.
        $this->anAccount('9999', null);
        $this->assertSame(1, DB::table('ledger_accounts')->where('code', '9999')->delete());
    }

    public function test_a_discarded_draft_takes_its_lines_with_it(): void
    {
        $this->writeTheLarkspurLedger();

        $draft = DB::table('journal_drafts')->insertGetId(['entry_date' => null, 'memo' => null, 'version' => 1, 'posted_entry_id' => null, 'created_by' => 1, 'created_at' => '2027-01-30 10:00:00', 'updated_at' => '2027-01-30 10:00:00']);
        DB::table('journal_draft_lines')->insert([
            ['draft_id' => $draft, 'line_no' => 1, 'account_id' => null, 'amount_minor' => null, 'contact_id' => null, 'memo' => 'not chosen yet'],
            ['draft_id' => $draft, 'line_no' => 2, 'account_id' => 1, 'amount_minor' => 0, 'contact_id' => null, 'memo' => null],
        ]);

        DB::table('journal_drafts')->where('id', $draft)->delete();

        $this->assertSame(0, DB::table('journal_draft_lines')->where('draft_id', $draft)->count());

        // A posted draft is its entry's source: the entry's foreign key keeps the entry, never the draft.
        $this->assertRefused(fn () => DB::table('journal_drafts')->insert(['entry_date' => '2026-01-02', 'memo' => 'twice', 'version' => 1, 'posted_entry_id' => 2, 'created_by' => 1, 'created_at' => '2027-01-30 10:00:00', 'updated_at' => '2027-01-30 10:00:00']));
    }

    /** Insert a bare entry, returning its id. */
    private function anEntry(string $number, string $sourceType, int $sourceId, string $event, ?int $reverses = null): int
    {
        return DB::table('ledger_entries')->insertGetId([
            'number' => $number,
            'entry_date' => '2026-12-31',
            'kind' => $reverses === null ? 'journal' : 'reversal',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'source_event' => $event,
            'memo' => 'A test entry',
            'reverses_entry_id' => $reverses,
            'posted_at' => '2026-12-31 12:00:00',
            'posted_by' => null,
            'fingerprint' => str_repeat('a', 64),
        ]);
    }

    private function anAccount(string $code, ?string $role): void
    {
        DB::table('ledger_accounts')->insert([
            'code' => $code, 'name' => 'Test '.$code, 'type' => 'asset', 'subtype' => 'bank', 'contra' => false, 'role' => $role,
            'description' => null, 'retired_at' => null, 'created_at' => '2026-12-31 12:00:00', 'updated_at' => '2026-12-31 12:00:00',
        ]);
    }

    private function assertRefused(callable $write): void
    {
        try {
            $write();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The database should have refused this row.');
    }
}
