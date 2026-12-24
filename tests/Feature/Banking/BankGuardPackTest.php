<?php

namespace Tests\Feature\Banking;

use App\Ledger\InsertOnlyTables;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesBankRows;
use Tests\Support\WritesInvoicingRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The guard pack's files for the bank's side (database/guards/{mysql,mariadb},
 * files 0008 and 0009): triggers that refuse any UPDATE or DELETE on the
 * thirteen insert-only tables, and ten CHECK constraints. The tests that apply
 * it need MySQL or MariaDB and are skipped on SQLite, which has no pack; what
 * the files say is checked on every engine. That the pack's triggers are
 * exactly those of the one list is LedgerGuardPackTest's.
 */
class BankGuardPackTest extends TestCase
{
    use RunsOnEngines;
    use WritesBankRows;
    use WritesInvoicingRows;
    use WritesTheLarkspurLedger;

    private const TRIGGERS_FILE = '0008_bank_insert_only.sql';

    private const CHECKS_FILE = '0009_bank_checks.sql';

    private const TABLES = [
        'bank_starts', 'bank_start_items', 'bank_start_removals', 'bank_imports', 'bank_import_removals', 'bank_lines', 'bank_matches', 'bank_match_lines', 'bank_match_removals',
        'reconciliations', 'reconciliation_undos', 'deposits', 'deposit_lines',
    ];

    /** Each constraint => its table and rows it refuses, as changes to the table's first row. */
    private const CHECKS = [
        'bank_start_items_line_or_old_item' => ['bank_start_items', [
            ['old_date' => '2025-12-22'], ['old_number' => '988'], ['ledger_line_id' => null], ['ledger_line_id' => null, 'old_number' => '988'],
        ]],
        'bank_start_items_amount_not_zero' => ['bank_start_items', [['ledger_line_id' => null, 'old_date' => '2025-12-22', 'amount_minor' => 0]]],
        'bank_imports_counts_add_up' => ['bank_imports', [['file_lines' => 8], ['left_out_count' => 2]]],
        'bank_imports_brings_in_a_line' => ['bank_imports', [['new_count' => 0, 'left_out_count' => 4]]],
        'bank_lines_amount_not_zero' => ['bank_lines', [['amount_minor' => 0, 'ordinal' => 9]]],
        'bank_match_lines_one_of_three' => ['bank_match_lines', [['bank_line_id' => null], ['start_item_id' => 1], ['ledger_line_id' => 1], ['ledger_line_id' => 1, 'start_item_id' => 1]]],
        'bank_match_lines_amount_not_zero' => ['bank_match_lines', [['amount_minor' => 0, 'bank_line_id' => 2]]],
        'reconciliations_figures_agree' => ['reconciliations', [['closing_minor' => 1], ['straddling_minor' => 1]]],
        'deposits_amount_above_zero' => ['deposits', [['amount_minor' => 0], ['amount_minor' => -1]]],
        'deposit_lines_amount_not_zero' => ['deposit_lines', [['amount_minor' => 0, 'line_no' => 9]]],
    ];

    /** @return array<string, array{string, string}> each engine, and the other */
    public static function engines(): array
    {
        return ['mysql' => ['mysql', 'mariadb'], 'mariadb' => ['mariadb', 'mysql']];
    }

    #[DataProvider('engines')]
    public function test_each_pack_holds_the_triggers_and_checks_of_the_banks_side(string $engine, string $other): void
    {
        $triggers = (string) file_get_contents(database_path("guards/{$engine}/".self::TRIGGERS_FILE));
        $checks = (string) file_get_contents(database_path("guards/{$engine}/".self::CHECKS_FILE));

        foreach (self::TABLES as $table) {
            $this->assertTrue(InsertOnlyTables::TABLES[$table]['guarded'], $table);

            foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $name => $event) {
                $this->assertStringContainsString("DROP TRIGGER IF EXISTS {$table}_no_{$name};", $triggers);
                $this->assertStringContainsString("CREATE TRIGGER {$table}_no_{$name} BEFORE {$event} ON {$table} FOR EACH ROW", $triggers);
            }
        }

        preg_match_all('/CREATE TRIGGER (\w+)/', $triggers, $made);
        $this->assertCount(2 * count(self::TABLES), $made[1], 'two triggers per table, no more');

        foreach (self::CHECKS as $check => [$table]) {
            $this->assertStringContainsString("TABLE_NAME = '{$table}'\n          AND CONSTRAINT_NAME = '{$check}'", $checks, 'each check is added only when it is not there yet');
            $this->assertStringContainsString("ALTER TABLE {$table} ADD CONSTRAINT {$check} CHECK (", $checks);
        }

        $this->assertSame(count(self::CHECKS), substr_count($checks, 'ADD CONSTRAINT'), 'ten checks, no more');

        // Every message fits SIGNAL's 128 characters.
        preg_match_all("/MESSAGE_TEXT = '((?:[^']|'')*)';/", $triggers, $messages);
        $this->assertCount(count($made[1]), $messages[1]);

        foreach ($messages[1] as $message) {
            $this->assertLessThanOrEqual(128, mb_strlen(str_replace("''", "'", $message)), $message);
        }

        // The two engines' files differ only in the engine's name on their first line.
        foreach ([self::TRIGGERS_FILE, self::CHECKS_FILE] as $file) {
            $this->assertSame(
                array_slice(file(database_path("guards/{$engine}/{$file}")) ?: [], 1),
                array_slice(file(database_path("guards/{$other}/{$file}")) ?: [], 1),
                $file,
            );
        }
    }

    public function test_a_raw_update_or_delete_of_any_table_is_refused_and_inserts_are_not(): void
    {
        $this->booksWithThePack();

        foreach (self::TABLES as $table) {
            $before = DB::table($table)->orderBy('id')->get()->all();
            $id = (int) DB::table($table)->orderByDesc('id')->value('id');

            $this->assertRefused(fn () => DB::update("update {$table} set id = id where id = ?", [$id]), 'insert-only', $table);
            $this->assertRefused(fn () => DB::delete("delete from {$table} where id = ?", [$id]), 'insert-only', $table);

            $this->assertEquals($before, DB::table($table)->orderBy('id')->get()->all(), $table);
        }

        // The two settings change as they always did.
        $this->assertSame(1, DB::table('bank_accounts')->update(['last_four' => '0001']));
        $this->assertSame(1, DB::table('bank_rules')->update(['sort_order' => 2]));
    }

    public function test_each_check_refuses_what_it_says_and_a_row_that_keeps_it_goes_in(): void
    {
        $this->booksWithThePack();
        $entry = DB::table('ledger_entries')->insertGetId([
            'number' => 'J-9699', 'entry_date' => '2027-05-20', 'kind' => 'journal', 'source_type' => 'test', 'source_id' => 9699, 'source_event' => 'posted',
            'memo' => 'A test entry', 'reverses_entry_id' => null, 'posted_at' => '2027-05-20 12:00:00', 'posted_by' => null, 'fingerprint' => str_repeat('e', 64),
        ]);
        $fresh = ['deposits' => ['entry_id' => $entry, 'request_key' => str_repeat('f', 32)], 'bank_imports' => ['request_key' => str_repeat('f', 32)], 'reconciliations' => ['request_key' => str_repeat('f', 32)]];
        $row = static fn (string $table, array $changes): array => array_merge(array_diff_key((array) DB::table($table)->orderBy('id')->first(), ['id' => true]), $fresh[$table] ?? [], $changes);

        foreach (self::CHECKS as $check => [$table, $wrong]) {
            foreach ($wrong as $changes) {
                $this->assertRefused(fn () => DB::table($table)->insert($row($table, $changes)), $check, (string) json_encode($changes));
            }
        }

        $kept = [
            'bank_start_items' => ['ledger_line_id' => null, 'old_date' => '2025-12-22'], 'bank_imports' => ['new_count' => 4, 'left_out_count' => 0], 'bank_lines' => ['ordinal' => 9],
            'bank_match_lines' => ['bank_line_id' => 2], 'reconciliations' => ['closing_minor' => 105, 'book_minor' => 90, 'outstanding_minor' => -10, 'straddling_minor' => 5], 'deposits' => ['amount_minor' => 1],
            'deposit_lines' => ['line_no' => 9, 'amount_minor' => -1],
        ];

        foreach ($kept as $table => $changes) {
            $this->assertTrue(DB::table($table)->insert($row($table, $changes)), $table);
        }
    }

    /** The books' rows, and the pack applied twice: each file can run again without harm. */
    private function booksWithThePack(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();
        $this->writeBankRows();

        foreach (['first', 'second'] as $time) {
            [$exit, $output] = $this->artisanRun('anvil:guards:apply');

            $this->assertSame(0, $exit, "{$time} time: {$output}");
            $this->assertStringContainsString(self::TRIGGERS_FILE, $output);
            $this->assertStringContainsString(self::CHECKS_FILE, $output);
        }
    }

    private function assertRefused(callable $write, string $because, string $where = ''): void
    {
        try {
            $write();
        } catch (PDOException $e) {
            $this->assertStringContainsString($because, $e->getMessage(), $where);

            return;
        }

        $this->fail("The database should have refused this ({$because}) {$where}.");
    }
}
