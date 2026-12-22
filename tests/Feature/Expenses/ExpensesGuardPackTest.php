<?php

namespace Tests\Feature\Expenses;

use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesExpenseRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The guard pack's files for expenses (database/guards/{mysql,mariadb}, files
 * 0006 and 0007): triggers that refuse any UPDATE or DELETE on the five
 * insert-only tables, and four CHECK constraints (an expense above zero, its
 * line not zero, a transfer above zero and between two different accounts).
 * The tests that apply it need MySQL or MariaDB and are skipped on SQLite,
 * which has no pack; what the files say is checked on every engine. That the
 * pack's triggers are exactly those of the one list is LedgerGuardPackTest's.
 */
class ExpensesGuardPackTest extends TestCase
{
    use RunsOnEngines;
    use WritesExpenseRows;
    use WritesTheLarkspurLedger;

    private const TRIGGERS_FILE = '0006_expenses_insert_only.sql';

    private const CHECKS_FILE = '0007_expenses_checks.sql';

    private const TABLES = ['expenses', 'expense_lines', 'transfers', 'receipts', 'receipt_removals'];

    /** Each constraint => its table and what it says. */
    private const CHECKS = [
        'expenses_amount_above_zero' => ['expenses', 'amount_minor > 0'],
        'expense_lines_amount_not_zero' => ['expense_lines', 'amount_minor <> 0'],
        'transfers_amount_above_zero' => ['transfers', 'amount_minor > 0'],
        'transfers_accounts_differ' => ['transfers', 'from_account_id <> to_account_id'],
    ];

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'mariadb' => ['mariadb']];
    }

    #[DataProvider('engines')]
    public function test_each_pack_holds_the_triggers_and_checks_of_expenses(string $engine): void
    {
        $triggers = (string) file_get_contents(database_path("guards/{$engine}/".self::TRIGGERS_FILE));
        $checks = (string) file_get_contents(database_path("guards/{$engine}/".self::CHECKS_FILE));

        foreach (self::TABLES as $table) {
            foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $name => $event) {
                $this->assertStringContainsString("DROP TRIGGER IF EXISTS {$table}_no_{$name};", $triggers);
                $this->assertStringContainsString("CREATE TRIGGER {$table}_no_{$name} BEFORE {$event} ON {$table} FOR EACH ROW", $triggers);
            }
        }

        preg_match_all('/CREATE TRIGGER (\w+)/', $triggers, $made);
        $this->assertCount(2 * count(self::TABLES), $made[1], 'two triggers per table, no more');

        foreach (self::CHECKS as $check => [$table, $rule]) {
            $this->assertStringContainsString("TABLE_NAME = '{$table}'\n          AND CONSTRAINT_NAME = '{$check}'", $checks, 'each check is added only when it is not there yet');
            $this->assertStringContainsString("ALTER TABLE {$table} ADD CONSTRAINT {$check} CHECK ({$rule})", $checks);
        }

        $this->assertSame(count(self::CHECKS), substr_count($checks, 'ADD CONSTRAINT'), 'four checks, no more');

        // Every message fits SIGNAL's 128 characters.
        preg_match_all("/MESSAGE_TEXT = '((?:[^']|'')*)';/", $triggers, $messages);
        $this->assertCount(count($made[1]), $messages[1]);

        foreach ($messages[1] as $message) {
            $this->assertLessThanOrEqual(128, mb_strlen(str_replace("''", "'", $message)), $message);
        }

        // The two engines' files differ only in the engine's name on their first line.
        $other = $engine === 'mysql' ? 'mariadb' : 'mysql';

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
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->writeExpenseRows();
        $this->applyThePack();

        foreach (self::TABLES as $table) {
            $before = DB::table($table)->orderBy('id')->get()->all();
            $id = (int) DB::table($table)->orderByDesc('id')->value('id');

            $this->assertRefused(fn () => DB::update("update {$table} set id = id where id = ?", [$id]), 'insert-only', $table);
            $this->assertRefused(fn () => DB::delete("delete from {$table} where id = ?", [$id]), 'insert-only', $table);

            $this->assertEquals($before, DB::table($table)->orderBy('id')->get()->all(), $table);
        }

        // Adding is untouched: a removal of another receipt.
        $removals = DB::table('receipt_removals')->count();
        DB::table('receipt_removals')->insert($this->copyOf('receipt_removals', [
            'receipt_id' => DB::table('receipts')->where('document_type', 'transfer')->value('id'), 'request_key' => str_repeat('9', 32),
        ]));
        $this->assertSame($removals + 1, DB::table('receipt_removals')->count());
    }

    public function test_the_checks_refuse_amounts_not_above_zero_a_line_of_zero_and_a_transfer_to_the_same_account(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->writeExpenseRows();
        $this->applyThePack();

        foreach (['expenses' => 'J-971', 'transfers' => 'J-972'] as $table => $number) {
            $row = $this->copyOf($table, ['entry_id' => $this->bareEntry($number.'1'), 'request_key' => str_repeat('9', 32)]);

            foreach ([0, -1] as $amount) {
                $this->assertRefused(fn () => DB::table($table)->insert(['amount_minor' => $amount] + $row), "{$table}_amount_above_zero");
            }

            if ($table === 'transfers') {
                $this->assertRefused(fn () => DB::table($table)->insert(['to_account_id' => $row['from_account_id']] + $row), 'transfers_accounts_differ');
            }

            // One cent is an amount.
            DB::table($table)->insert(['amount_minor' => 1] + $row);
            $this->assertSame(1, DB::table($table)->where('amount_minor', 1)->count());
        }

        $line = $this->copyOf('expense_lines', ['line_no' => 9]);
        $this->assertRefused(fn () => DB::table('expense_lines')->insert(['amount_minor' => 0] + $line), 'expense_lines_amount_not_zero');

        // A line below zero is a credit on the same payment.
        DB::table('expense_lines')->insert(['amount_minor' => -1] + $line);
        $this->assertSame(1, DB::table('expense_lines')->where('amount_minor', -1)->count());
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

    private function bareEntry(string $number): int
    {
        return DB::table('ledger_entries')->insertGetId([
            'number' => $number, 'entry_date' => '2027-05-20', 'kind' => 'journal', 'source_type' => 'test', 'source_id' => (int) substr($number, 2),
            'source_event' => 'posted', 'memo' => 'A test entry', 'reverses_entry_id' => null, 'posted_at' => '2027-05-20 12:00:00', 'posted_by' => null,
            'fingerprint' => str_repeat('e', 64),
        ]);
    }

    /** Applied twice: each file can run again without harm. */
    private function applyThePack(): void
    {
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
