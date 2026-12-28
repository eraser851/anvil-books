<?php

namespace Tests\Feature\Recurring;

use Anvil\Platform\Transfer\TableCatalog;
use App\Ledger\InsertOnlyTables;
use App\Models\JournalDraft;
use App\Models\Schedule;
use App\Models\ScheduleLine;
use App\Models\ScheduleOccurrence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Feature\Invoicing\InvoicingTablesTest;
use Tests\Support\WritesScheduleRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The tables of schedules (the recurring documents plan's section N) on
 * whichever engine ANVIL_TEST_DB selects: they have the plan's columns and take
 * rows as the plan shapes them, their keys refuse what the plan says the
 * database refuses (one attempt answered twice, a delete of anything a row
 * names), the models read the rows back, no name is a word MySQL or MariaDB
 * reserves, and the migrations go onto books that already hold rows.
 */
class SchedulesTablesTest extends TestCase
{
    use RunsOnEngines;
    use WritesScheduleRows;
    use WritesTheLarkspurLedger;

    /** Section N's tables and their columns; "?" marks one that may be empty. */
    private const COLUMNS = [
        'schedules' => ['id', 'kind', 'name', 'contact_id?', 'every', 'unit', 'first_date', 'last_date?', 'times?', 'memo?', 'account_id?', 'method?', 'version', 'retired_at?', 'form_key?', 'created_by?', 'created_at?', 'updated_at?'],
        'schedule_lines' => ['id', 'schedule_id', 'line_no', 'item_id?', 'account_id', 'contact_id?', 'description?', 'quantity?', 'unit_price_minor?', 'amount_minor?', 'taxable', 'memo?'],
        'schedule_occurrences' => ['id', 'schedule_id', 'due_date', 'attempt', 'answer', 'document_type?', 'document_id?', 'reason?', 'recorded_at', 'recorded_by?'],
    ];

    private const MIGRATIONS = [
        '2026_12_27_100000_create_schedules_tables',
        '2026_12_27_100100_create_schedule_occurrences_table',
        '2026_12_27_100200_add_reverse_on_to_journal_drafts_table',
    ];

    /** @return array<string, int> */
    private function books(): array
    {
        $this->writeTheLarkspurLedger();

        return $this->writeScheduleRows();
    }

    public function test_the_tables_have_section_ns_columns_and_indexes(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $this->assertSame($columns, array_map(static fn (array $column): string => $column['name'].($column['nullable'] ? '?' : ''), Schema::getColumns($table)), $table);
        }

        $this->assertTrue(Schema::hasIndex('schedules', ['form_key'], 'unique'));
        $this->assertTrue(Schema::hasIndex('schedule_lines', ['schedule_id', 'line_no'], 'unique'));
        $this->assertTrue(Schema::hasIndex('schedule_occurrences', ['schedule_id', 'due_date', 'attempt'], 'unique'));
        $this->assertTrue(Schema::hasIndex('schedule_occurrences', ['document_type', 'document_id']));
        $this->assertFalse(Schema::hasIndex('schedule_occurrences', ['document_type', 'document_id'], 'unique'));
        $this->assertTrue(collect(Schema::getColumns('journal_drafts'))->firstWhere('name', 'reverse_on')['nullable'] ?? false);
    }

    public function test_every_table_takes_the_rows_section_n_shapes_and_only_the_answers_are_insert_only(): void
    {
        $counts = $this->books();
        $this->assertSame(array_keys(self::COLUMNS), array_keys($counts));

        foreach ($counts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table);
            $this->assertSame($table === 'schedule_occurrences', array_key_exists($table, InsertOnlyTables::TABLES), $table);
        }
    }

    public function test_no_name_is_a_reserved_word(): void
    {
        foreach (array_keys(self::COLUMNS) as $table) {
            foreach ([$table, ...Schema::getColumnListing($table)] as $name) {
                $this->assertNotContains(strtolower($name), InvoicingTablesTest::RESERVED, "{$table}: {$name} is a reserved word on MySQL or MariaDB");
            }
        }
    }

    public function test_the_keys_refuse_what_the_plan_says_the_database_refuses(): void
    {
        $this->books();

        $this->assertRefused(fn () => DB::table('schedule_occurrences')->insert($this->copyOf('schedule_occurrences', [])), 'one attempt answered twice');
        $this->assertRefused(fn () => DB::table('schedule_occurrences')->insert($this->copyOf('schedule_occurrences', ['answer' => 'skipped', 'document_type' => null, 'document_id' => null])), 'whatever the second answer is');
        DB::table('schedule_occurrences')->insert($this->copyOf('schedule_occurrences', ['attempt' => 3]));
        DB::table('schedule_occurrences')->insert($this->copyOf('schedule_occurrences', ['due_date' => '2027-02-28']));
        $this->assertRefused(fn () => DB::table('schedule_lines')->insert($this->copyOf('schedule_lines', [])), 'a line number twice');
        $this->assertRefused(fn () => DB::table('schedules')->insert($this->copyOf('schedules', [])), 'one form twice');
        DB::table('schedules')->insert($this->copyOf('schedules', ['form_key' => null]));
        DB::table('schedules')->insert($this->copyOf('schedules', ['form_key' => null]));
    }

    public function test_everything_a_row_names_must_exist_and_cannot_be_deleted(): void
    {
        $this->books();
        $names = ['schedules' => ['contact_id', 'account_id'], 'schedule_lines' => ['schedule_id', 'item_id', 'account_id', 'contact_id'], 'schedule_occurrences' => ['schedule_id']];

        foreach ($names as $table => $columns) {
            $keys = Schema::getForeignKeys($table);
            $this->assertEqualsCanonicalizing($columns, array_merge(...array_column($keys, 'columns')), "{$table}: its foreign keys");

            foreach ($keys as $key) {
                $this->assertContains(strtolower($key['on_delete']), ['restrict', 'no action'], "{$table}: a delete is refused, not carried on");
            }

            $fresh = array_filter(['form_key' => null, 'line_no' => 9, 'attempt' => 9], static fn (string $column): bool => Schema::hasColumn($table, $column), ARRAY_FILTER_USE_KEY);

            foreach ($columns as $column) {
                $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, [$column => 999999] + $fresh)), "{$table}.{$column} that does not exist");
            }

            $this->assertTrue(DB::table($table)->insert($this->copyOf($table, $fresh)), $table);
        }

        $this->assertRefused(fn () => DB::table('items')->delete(), 'an item a schedule names');
        $this->assertRefused(fn () => DB::table('contacts')->where('id', DB::table('schedules')->whereNotNull('contact_id')->orderBy('id')->value('contact_id'))->delete(), 'a contact a schedule names');
        DB::table('schedule_lines')->delete();
        $this->assertRefused(fn () => DB::table('schedules')->delete(), 'a schedule with an answer');
    }

    public function test_the_models_read_the_rows_and_what_they_name(): void
    {
        $this->books();
        [$rent, $draw, $used, $visit] = Schedule::query()->orderBy('id')->get()->all();

        $this->assertSame(['2027-01-31', '2028-01-31', null, 1, false], [$rent->first_date, $rent->last_date, $rent->times, $rent->version, $rent->isRetired()]);
        $this->assertSame([[1, 'made'], [2, 'made']], $rent->occurrences->map(static fn (ScheduleOccurrence $row): array => [$row->attempt, $row->answer])->all());
        $this->assertSame([$rent->id, true], [$rent->occurrences->first()?->schedule->id, $rent->contact?->is_vendor]);
        $this->assertSame(['1020', null, 'bank_transfer', 2, 'week'], [$draw->account?->code, $draw->contact, $draw->method, $draw->every, $draw->unit]);
        $this->assertNull($draw->lines->sole()->amount_minor);
        $this->assertSame([['6020', 5350], ['1300', -5350]], $used->lines->map(static fn (ScheduleLine $line): array => [$line->account->code, $line->amount_minor])->all());
        $line = $visit->lines->sole();
        $this->assertSame(['1.2500', 16500, true, $visit->id, true], [$line->quantity, $line->unit_price_minor, $line->taxable, $line->schedule->id, $visit->isRetired()]);
        $this->assertSame([], array_diff(ScheduleOccurrence::query()->whereNotNull('document_type')->pluck('document_type')->all(), ScheduleOccurrence::DOCUMENT_TYPES));

        $draft = JournalDraft::query()->create(['entry_date' => '2027-12-31', 'memo' => 'Accrued', 'version' => 1, 'reverse_on' => '2028-01-01']);
        $this->assertSame('2028-01-01', JournalDraft::query()->findOrFail($draft->id)->reverse_on);
    }

    public function test_the_tables_travel_in_foreign_key_order(): void
    {
        $order = array_flip(TableCatalog::read(DB::connection())->names());

        foreach (array_keys(self::COLUMNS) as $table) {
            $this->assertArrayHasKey($table, $order, "{$table} travels in exports and backups");

            foreach (Schema::getForeignKeys($table) as $key) {
                $this->assertLessThan($order[$table], $order[$key['foreign_table']], "{$key['foreign_table']} goes before {$table}");
            }
        }
    }

    public function test_the_migrations_go_onto_books_that_hold_rows_and_come_off_again(): void
    {
        $migrations = array_map(static fn (string $name): object => require database_path("migrations/{$name}.php"), self::MIGRATIONS);

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        foreach (array_keys(self::COLUMNS) as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        $this->assertFalse(Schema::hasColumn('journal_drafts', 'reverse_on'));
        $this->writeTheLarkspurLedger();
        DB::table('journal_drafts')->insert(['entry_date' => '2027-05-01', 'memo' => 'A draft from before', 'version' => 1, 'created_at' => '2027-05-01 12:00:00', 'updated_at' => '2027-05-01 12:00:00']);
        [$lines, $draft] = [DB::table('ledger_lines')->orderBy('id')->get()->all(), (array) DB::table('journal_drafts')->first()];

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertEquals($lines, DB::table('ledger_lines')->orderBy('id')->get()->all());
        $this->assertEquals([...$draft, 'reverse_on' => null], (array) DB::table('journal_drafts')->first());
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);
        $this->writeScheduleRows();
    }

    /**
     * The table's first row without its id, with some columns changed.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function copyOf(string $table, array $changes): array
    {
        return array_merge(array_diff_key((array) DB::table($table)->orderBy('id')->first(), ['id' => true]), $changes);
    }

    private function assertRefused(callable $write, string $why): void
    {
        try {
            $write();
        } catch (PDOException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The database should have refused this row. '.$why);
    }
}
