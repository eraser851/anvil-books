<?php

namespace Tests\Feature\Bills;

use App\Ledger\InsertOnlyTables;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesBillRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The guard pack's files for bills (database/guards/{mysql,mariadb}, files
 * 0010 and 0011): triggers that refuse any UPDATE or DELETE on the eight
 * insert-only tables, and ten CHECK constraints. The tests that apply
 * it need MySQL or MariaDB and are skipped on SQLite, which has no pack; what
 * the files say is checked on every engine, and so is each check's expression,
 * asked of sound and of wrong rows as a query. That the pack's triggers are
 * exactly those of the one list is LedgerGuardPackTest's.
 */
class BillsGuardPackTest extends TestCase
{
    use RunsOnEngines;
    use WritesBillRows;
    use WritesTheLarkspurLedger;

    private const TRIGGERS_FILE = '0010_bills_insert_only.sql';

    private const CHECKS_FILE = '0011_bills_checks.sql';

    private const TABLES = [
        'vendor_bills', 'vendor_bill_lines', 'vendor_credits', 'vendor_credit_lines', 'bill_payments', 'bill_applications', 'vendor_credit_refunds', 'vendor_credit_draws',
    ];

    /** Each constraint => its table and rows it refuses, as changes to the row of KEPT, which it takes. */
    private const CHECKS = [
        'vendor_bills_total_above_zero' => ['vendor_bills', [['total_minor' => 0], ['total_minor' => -1]]],
        'vendor_bills_entry_unless_carried_in' => ['vendor_bills', [['entry_id' => null], ['kind' => 'carried_in']]],
        'vendor_bill_lines_amount_not_zero' => ['vendor_bill_lines', [['amount_minor' => 0]]],
        'vendor_credits_total_above_zero' => ['vendor_credits', [['total_minor' => 0], ['total_minor' => -1]]],
        'vendor_credits_entry_unless_carried_in' => ['vendor_credits', [['entry_id' => null], ['kind' => 'carried_in']]],
        'vendor_credit_lines_amount_not_zero' => ['vendor_credit_lines', [['amount_minor' => 0]]],
        'bill_payments_amount_above_zero' => ['bill_payments', [['amount_minor' => 0], ['amount_minor' => -1]]],
        'bill_applications_sign_agrees' => ['bill_applications', [['amount_minor' => 0], ['amount_minor' => -1], ['releases_application_id' => 1], ['releases_application_id' => 1, 'amount_minor' => 0]]],
        'vendor_credit_refunds_amount_above_zero' => ['vendor_credit_refunds', [['amount_minor' => 0], ['amount_minor' => -1]]],
        'vendor_credit_draws_amount_above_zero' => ['vendor_credit_draws', [['amount_minor' => 0], ['amount_minor' => -1]]],
    ];

    /** Changes to a table's first row that make a new one the checks take ("entry" is a free entry's id). */
    private const KEPT = [
        'vendor_bills' => ['kind' => 'bill', 'entry_id' => 'entry', 'total_minor' => 1], 'vendor_bill_lines' => ['line_no' => 9, 'amount_minor' => -1],
        'vendor_credits' => ['kind' => 'vendor_credit', 'entry_id' => 'entry', 'total_minor' => 1], 'vendor_credit_lines' => ['line_no' => 9, 'amount_minor' => -1],
        'bill_payments' => ['entry_id' => 'entry', 'amount_minor' => 1], 'bill_applications' => ['amount_minor' => 1],
        'vendor_credit_refunds' => ['entry_id' => 'entry', 'amount_minor' => 1], 'vendor_credit_draws' => ['from_id' => 9, 'amount_minor' => 1],
    ];

    /** @return array<string, array{string, string}> each engine, and the other */
    public static function engines(): array
    {
        return ['mysql' => ['mysql', 'mariadb'], 'mariadb' => ['mariadb', 'mysql']];
    }

    #[DataProvider('engines')]
    public function test_each_pack_holds_the_triggers_and_checks_of_bills(string $engine, string $other): void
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

    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function test_what_each_check_says_holds_for_sound_rows_and_not_for_the_wrong_ones(string $engine): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeBillRows();
        $this->freeEntry();
        $checks = (string) file_get_contents(database_path("guards/{$engine}/".self::CHECKS_FILE));

        // The pack is not applied here, so this runs on SQLite too: each expression is asked of the rows as a query.
        foreach (self::CHECKS as $check => [$table, $wrong]) {
            $this->assertSame(1, preg_match("/ADD CONSTRAINT {$check} CHECK \\((.+)\\)',$/m", $checks, $found), $check);
            $broken = 'not ('.str_replace("''", "'", $found[1]).')';
            $this->assertSame(0, DB::table($table)->whereRaw($broken)->count(), "{$check}: the rows as they are");

            foreach ($wrong as $changes) {
                DB::beginTransaction();
                DB::table($table)->insert($this->rowOf($table, $changes));
                $this->assertSame(1, DB::table($table)->whereRaw($broken)->count(), $check.' '.json_encode($changes));
                DB::rollBack();
            }

            DB::beginTransaction();
            DB::table($table)->insert($this->rowOf($table, []));
            $this->assertSame(0, DB::table($table)->whereRaw($broken)->count(), "{$check}: a row that keeps it");
            DB::rollBack();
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

        // The setting changes as it always did.
        $this->assertSame(1, DB::table('payables_settings')->update(['start_date' => '2027-05-02']));
    }

    public function test_each_check_refuses_what_it_says_and_a_row_that_keeps_it_goes_in(): void
    {
        $this->booksWithThePack();
        $this->freeEntry();

        foreach (self::CHECKS as $check => [$table, $wrong]) {
            foreach ($wrong as $changes) {
                $this->assertRefused(fn () => DB::table($table)->insert($this->rowOf($table, $changes)), $check, (string) json_encode($changes));
            }
        }

        foreach (array_keys(self::KEPT) as $table) {
            $this->assertTrue(DB::table($table)->insert($this->rowOf($table, [])), $table);
        }

        // A carried-in item, and a release, are taken too.
        foreach (['vendor_bills', 'vendor_credits'] as $table) {
            $this->assertTrue(DB::table($table)->insert($this->rowOf($table, ['kind' => 'carried_in', 'entry_id' => null, 'request_key' => str_repeat('e', 32)])), $table);
        }

        $this->assertTrue(DB::table('bill_applications')->insert($this->rowOf('bill_applications', ['releases_application_id' => 1, 'amount_minor' => -1, 'line_no' => 2])));
    }

    /** An entry no document has, for a new row to name. */
    private function freeEntry(): void
    {
        DB::table('ledger_entries')->insert([
            'number' => 'J-9799', 'entry_date' => '2027-05-20', 'kind' => 'journal', 'source_type' => 'test', 'source_id' => 9799, 'source_event' => 'posted',
            'memo' => 'A test entry', 'reverses_entry_id' => null, 'posted_at' => '2027-05-20 12:00:00', 'posted_by' => null, 'fingerprint' => str_repeat('e', 64),
        ]);
    }

    /**
     * A new row the checks take (KEPT), with some columns changed.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function rowOf(string $table, array $changes): array
    {
        $entry = DB::table('ledger_entries')->where('number', 'J-9799')->value('id');
        $kept = array_map(static fn (mixed $value): mixed => $value === 'entry' ? $entry : $value, self::KEPT[$table]);
        $first = (array) DB::table($table)->orderBy('id')->first();

        return array_merge(array_diff_key($first, ['id' => true]), isset($first['request_key']) ? ['request_key' => str_repeat('f', 32)] : [], $kept, $changes);
    }

    /** The books' rows, and the pack applied twice: each file can run again without harm. */
    private function booksWithThePack(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->writeBillRows();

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
