<?php

namespace Tests\Feature\Banking;

use Anvil\Platform\Transfer\TableCatalog;
use App\Ledger\InsertOnlyTables;
use App\Models\BankAccount;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankRule;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\Deposit;
use App\Models\Reconciliation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Feature\Invoicing\InvoicingTablesTest;
use Tests\Support\WritesBankRows;
use Tests\Support\WritesInvoicingRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The tables of the bank's side (the bank import plan's section M) on
 * whichever engine ANVIL_TEST_DB selects: they have the plan's columns and
 * take rows as the plan shapes them, their keys refuse what the plan says the
 * database refuses (a request key or an entry named twice, the same bank line
 * twice, a second removal of a start, an import, a match or a statement, a
 * delete of anything a row names), the models read the rows back, no name is a
 * word MySQL or MariaDB reserves, and the migrations go onto books that
 * already hold rows. Only the start has a service yet.
 */
class BankTablesTest extends TestCase
{
    use RunsOnEngines;
    use WritesBankRows;
    use WritesInvoicingRows;
    use WritesTheLarkspurLedger;

    /** Section M's tables and their columns; "?" marks one that may be empty. */
    private const COLUMNS = [
        'bank_accounts' => ['id', 'account_id', 'file_key?', 'last_four?', 'csv_answers?', 'sign_answer?', 'created_at?', 'updated_at?'],
        'bank_starts' => ['id', 'account_id', 'start_date', 'bank_minor', 'book_minor', 'last_entry_id', 'request_key', 'started_at', 'started_by?'],
        'bank_start_items' => ['id', 'bank_start_id', 'ledger_line_id?', 'old_date?', 'old_number?', 'amount_minor'],
        'bank_start_removals' => ['id', 'bank_start_id', 'reason?', 'removed_at', 'removed_by?'],
        'bank_imports' => [
            'id', 'account_id', 'format', 'file_name?', 'size_bytes?', 'sha256?', 'first_date', 'last_date', 'bank_balance_minor?', 'bank_balance_date?', 'file_lines',
            'new_count', 'already_here_count', 'looks_alike_count', 'before_start_count', 'reconciled_count', 'left_out_count', 'request_key', 'imported_at', 'imported_by?',
        ],
        'bank_import_removals' => ['id', 'bank_import_id', 'reason', 'removed_at', 'removed_by?'],
        'bank_lines' => ['id', 'bank_import_id', 'account_id', 'line_date', 'amount_minor', 'description', 'memo?', 'check_number?', 'fitid?', 'identity', 'ordinal', 'flag?'],
        'bank_rules' => ['id', 'sort_order', 'account_id?', 'how', 'text', 'direction', 'amount_minor?', 'kind', 'contact_id?', 'to_account_id?', 'memo?', 'retired_at?', 'created_at?', 'updated_at?'],
        'bank_matches' => ['id', 'account_id', 'made', 'rule_id?', 'document_type?', 'document_id?', 'reason?', 'request_key', 'matched_at', 'matched_by?'],
        'bank_match_lines' => ['id', 'bank_match_id', 'bank_line_id?', 'ledger_line_id?', 'start_item_id?', 'amount_minor'],
        'bank_match_removals' => ['id', 'bank_match_id', 'reason?', 'removed_at', 'removed_by?'],
        'reconciliations' => [
            'id', 'account_id', 'end_date', 'closing_minor', 'book_minor', 'outstanding_minor', 'straddling_minor', 'bank_line_count', 'outstanding_count', 'straddling_count',
            'last_entry_id', 'last_match_id', 'request_key', 'finished_at', 'finished_by?',
        ],
        'reconciliation_undos' => ['id', 'reconciliation_id', 'reason', 'undone_at', 'undone_by?'],
        'deposits' => ['id', 'kind', 'account_id', 'deposit_date', 'amount_minor', 'memo?', 'returned_payment_id?', 'entry_id', 'request_key', 'recorded_at', 'recorded_by?'],
        'deposit_lines' => ['id', 'deposit_id', 'line_no', 'customer_payment_id?', 'account_id', 'amount_minor', 'memo?'],
    ];

    /** The indexes, by the columns they cover, and whether each is unique. */
    private const INDEXES = [
        'bank_accounts' => [[['account_id'], true], [['file_key'], true]],
        'bank_starts' => [[['request_key'], true], [['account_id', 'start_date'], false]],
        'bank_start_items' => [[['bank_start_id', 'ledger_line_id'], true]],
        'bank_start_removals' => [[['bank_start_id'], true]],
        'bank_imports' => [[['request_key'], true], [['account_id', 'last_date'], false]],
        'bank_import_removals' => [[['bank_import_id'], true]],
        'bank_lines' => [[['account_id', 'identity', 'ordinal'], true], [['bank_import_id'], false], [['account_id', 'line_date'], false], [['account_id', 'fitid'], false]],
        'bank_rules' => [],
        'bank_matches' => [[['request_key'], true], [['account_id'], false], [['document_type', 'document_id'], false]],
        'bank_match_lines' => [
            [['bank_line_id', 'bank_match_id'], true], [['ledger_line_id', 'bank_match_id'], true], [['start_item_id', 'bank_match_id'], true], [['bank_match_id'], false],
        ],
        'bank_match_removals' => [[['bank_match_id'], true]],
        'reconciliations' => [[['request_key'], true], [['account_id', 'end_date'], false]],
        'reconciliation_undos' => [[['reconciliation_id'], true]],
        'deposits' => [[['request_key'], true], [['entry_id'], true], [['account_id', 'deposit_date'], false], [['deposit_date'], false], [['returned_payment_id'], false]],
        'deposit_lines' => [[['deposit_id', 'line_no'], true], [['customer_payment_id'], false]],
    ];

    /** The migrations, in the order they run. */
    private const MIGRATIONS = [
        '2026_12_23_100000_create_bank_accounts_table',
        '2026_12_23_100100_create_bank_starts_tables',
        '2026_12_23_100200_create_bank_imports_tables',
        '2026_12_23_100300_create_deposits_tables',
        '2026_12_23_100400_create_bank_rules_table',
        '2026_12_23_100500_create_bank_matches_tables',
        '2026_12_23_100600_create_reconciliations_tables',
    ];

    private function books(): array
    {
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();

        return $this->writeBankRows();
    }

    public function test_the_tables_have_section_ms_columns_and_indexes(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $found = array_map(static fn (array $column): string => $column['name'].($column['nullable'] ? '?' : ''), Schema::getColumns($table));
            $this->assertSame($columns, $found, $table);

            foreach (self::INDEXES[$table] as [$covers, $unique]) {
                $this->assertTrue(Schema::hasIndex($table, $covers, $unique ? 'unique' : null), "{$table}: an index on ".implode(', ', $covers));
            }
        }
    }

    public function test_every_table_takes_the_rows_section_m_shapes_and_all_but_the_settings_are_insert_only(): void
    {
        $counts = $this->books();
        $this->assertSame(array_keys(self::COLUMNS), array_keys($counts));

        foreach ($counts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table);
            $this->assertSame(! in_array($table, ['bank_accounts', 'bank_rules'], true), array_key_exists($table, InsertOnlyTables::TABLES), $table);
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
        $other = ['request_key' => str_repeat('f', 32)];

        // One form, one row; and one entry, one deposit.
        foreach (['bank_starts', 'bank_imports', 'bank_matches', 'reconciliations'] as $table) {
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, [])), "{$table}: the same request key");
            DB::table($table)->insert($this->copyOf($table, $other));
        }

        $this->assertRefused(fn () => DB::table('deposits')->insert($this->copyOf('deposits', $other)), 'the same entry');

        // Each is taken off once.
        foreach (['bank_start_removals', 'bank_import_removals', 'bank_match_removals', 'reconciliation_undos'] as $table) {
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, [])), "{$table}: a second one");
        }

        // The same bank line is there once; the next one alike has the next ordinal.
        $this->assertRefused(fn () => DB::table('bank_lines')->insert($this->copyOf('bank_lines', [])), 'the same line');
        DB::table('bank_lines')->insert($this->copyOf('bank_lines', ['ordinal' => 2]));
        $this->assertRefused(fn () => DB::table('bank_lines')->insert($this->copyOf('bank_lines', ['ordinal' => 3, 'description' => null])), 'no description');

        // A money line is ticked once on a start; old items have none, however many there are.
        $this->assertRefused(fn () => DB::table('bank_start_items')->insert($this->copyOf('bank_start_items', [])), 'a line ticked twice');
        DB::table('bank_start_items')->insert($this->copyOf('bank_start_items', ['ledger_line_id' => null, 'old_date' => '2025-12-01']));

        // A line is in a match once, whichever of the three it is.
        foreach (['bank_line_id', 'ledger_line_id', 'start_item_id'] as $column) {
            $row = array_diff_key((array) DB::table('bank_match_lines')->whereNotNull($column)->first(), ['id' => true]);
            $this->assertRefused(fn () => DB::table('bank_match_lines')->insert($row), "the same {$column} twice in a match");
        }

        $this->assertRefused(fn () => DB::table('deposit_lines')->insert($this->copyOf('deposit_lines', [])), 'a line number twice');

        // One setting an account, and a file's key belongs to one account.
        $this->assertRefused(fn () => DB::table('bank_accounts')->insert($this->copyOf('bank_accounts', ['file_key' => null])), 'the same account');
        $card = (int) DB::table('ledger_accounts')->where('code', '2010')->value('id');
        $this->assertRefused(fn () => DB::table('bank_accounts')->insert($this->copyOf('bank_accounts', ['account_id' => $card])), 'the same file key');

        // A reason is asked for where the plan asks for one.
        foreach (['bank_import_removals' => 'bank_import_id', 'reconciliation_undos' => 'reconciliation_id'] as $table => $column) {
            $free = (int) DB::table($column === 'bank_import_id' ? 'bank_imports' : 'reconciliations')->max('id');
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, [$column => $free, 'reason' => null])), "{$table}: no reason");
        }
    }

    public function test_everything_a_row_names_must_exist_and_cannot_be_deleted(): void
    {
        $this->books();
        $names = [
            'bank_accounts' => ['account_id'], 'bank_starts' => ['account_id'], 'bank_start_items' => ['bank_start_id', 'ledger_line_id'], 'bank_start_removals' => ['bank_start_id'],
            'bank_imports' => ['account_id'], 'bank_import_removals' => ['bank_import_id'], 'bank_lines' => ['bank_import_id', 'account_id'],
            'bank_rules' => ['account_id', 'contact_id', 'to_account_id'], 'bank_matches' => ['account_id', 'rule_id'],
            'bank_match_lines' => ['bank_match_id', 'bank_line_id', 'ledger_line_id', 'start_item_id'], 'bank_match_removals' => ['bank_match_id'],
            'reconciliations' => ['account_id'], 'reconciliation_undos' => ['reconciliation_id'], 'deposits' => ['account_id', 'returned_payment_id', 'entry_id'],
            'deposit_lines' => ['deposit_id', 'customer_payment_id', 'account_id'],
        ];

        foreach ($names as $table => $columns) {
            $keys = Schema::getForeignKeys($table);
            $this->assertEqualsCanonicalizing($columns, array_merge(...array_column($keys, 'columns')), "{$table}: its foreign keys");

            foreach ($keys as $key) {
                $this->assertContains(strtolower($key['on_delete']), ['restrict', 'no action'], "{$table}: a delete is refused, not carried on");
            }

            $fresh = array_filter(['request_key' => str_repeat('e', 32), 'ordinal' => 9, 'line_no' => 9], static fn (string $column): bool => Schema::hasColumn($table, $column), ARRAY_FILTER_USE_KEY);

            foreach ($columns as $column) {
                $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, [$column => 999999] + $fresh)), "{$table}.{$column} that does not exist");
            }
        }

        // Rows of the bank's side that others name.
        foreach (['bank_starts', 'bank_start_items', 'bank_imports', 'bank_lines', 'bank_matches', 'reconciliations', 'deposits', 'bank_rules'] as $table) {
            $this->assertRefused(fn () => DB::table($table)->delete(), "{$table}: something names a row");
        }
    }

    public function test_the_models_read_the_rows_and_what_they_name(): void
    {
        $this->books();

        $remembered = BankAccount::query()->firstOrFail();
        $this->assertSame(['1010', 'month_first'], [$remembered->account->code, $remembered->csv_answers['date_order']]);

        $start = BankStart::query()->orderBy('id')->firstOrFail();
        $this->assertSame(['1010', '2027-01-31', null], [$start->account->code, $start->start_date, $start->removal]);
        $this->assertCount(2, $start->items);
        $old = $start->items->last();
        $this->assertInstanceOf(BankStartItem::class, $old);
        $this->assertSame(['2025-12-22', '988', '-40.00', null, $start->id], [$old->old_date, $old->old_number, $old->amount()->toPlainString(), $old->ledgerLine, $old->start->id]);
        $this->assertSame($start->items->first()?->amount_minor, $start->items->first()?->ledgerLine?->amount_minor);
        $this->assertSame('The wrong month', BankStart::query()->orderByDesc('id')->firstOrFail()->removal?->reason);

        $import = BankImport::query()->orderBy('id')->firstOrFail();
        $this->assertSame([3, 9, 'csv', null], [$import->lines->count(), $import->file_lines, $import->format, $import->removal]);
        $line = BankLine::query()->orderBy('id')->firstOrFail();
        $this->assertSame(['CHECK 988', '-40.00', 'checking.csv', '1010'], [$line->description, $line->amount()->toPlainString(), $line->import->file_name, $line->account->code]);

        $match = BankMatch::query()->orderBy('id')->firstOrFail();
        $this->assertSame([$line->id, $old->id], [$match->lines->first()?->bankLine?->id, $match->lines->last()?->startItem?->id]);
        $rule = BankMatch::query()->whereHas('removal')->firstOrFail()->rule;
        $this->assertInstanceOf(BankRule::class, $rule);
        $this->assertSame(['1010', '6030', null, false], [$rule->account?->code, $rule->toAccount?->code, $rule->contact, $rule->isRetired()]);

        $statement = Reconciliation::query()->whereDoesntHave('undo')->firstOrFail();
        $this->assertSame([$statement->book_minor - $statement->outstanding_minor + $statement->straddling_minor, '2027-02-02'], [$statement->closing_minor, $statement->end_date]);

        $deposit = Deposit::query()->where('kind', Deposit::KIND_DEPOSIT)->firstOrFail();
        $this->assertSame($deposit->amount_minor, (int) $deposit->lines->sum('amount_minor'));
        $this->assertSame(['J-9608', null], [$deposit->entry->number, $deposit->returnedPayment]);
        $return = Deposit::query()->where('kind', Deposit::KIND_RETURN)->firstOrFail();
        $this->assertSame($deposit->lines->first()?->payment?->id, $return->returnedPayment?->id);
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

        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();
        $lines = DB::table('ledger_lines')->orderBy('id')->get()->all();

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertEquals($lines, DB::table('ledger_lines')->orderBy('id')->get()->all());
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);
        $this->writeBankRows();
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
