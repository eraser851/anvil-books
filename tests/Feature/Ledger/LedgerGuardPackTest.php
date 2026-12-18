<?php

namespace Tests\Feature\Ledger;

use App\Ledger\InsertOnlyTables;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The ledger's guard pack (database/guards/{mysql,mariadb}): triggers that
 * refuse any UPDATE or DELETE on ledger_entries and ledger_lines, and two
 * CHECK constraints (a line's amount is not zero; an account's code is 3 to 6
 * digits). The tests that apply it need MySQL or MariaDB and are skipped on
 * SQLite, which has no pack; what the files say is checked on every engine.
 */
class LedgerGuardPackTest extends TestCase
{
    use RunsOnEngines;
    use WritesTheLarkspurLedger;

    private const CHECKS = ['ledger_lines_amount_not_zero', 'ledger_accounts_code_digits'];

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'mariadb' => ['mariadb']];
    }

    #[DataProvider('engines')]
    public function test_each_pack_holds_the_triggers_and_checks_and_can_run_again(string $engine): void
    {
        $sql = '';

        foreach (glob(database_path("guards/{$engine}/*.sql")) ?: [] as $file) {
            $sql .= (string) file_get_contents($file)."\n";
        }

        foreach (self::triggers() as $trigger) {
            $this->assertStringContainsString("DROP TRIGGER IF EXISTS {$trigger};", $sql);
            $this->assertStringContainsString("CREATE TRIGGER {$trigger} BEFORE", $sql);
        }

        // The pack has triggers for the guarded tables of the one list, and for no other table.
        preg_match_all('/CREATE TRIGGER \w+ BEFORE (?:UPDATE|DELETE) ON (\w+)/i', $sql, $matches);
        $this->assertSame(InsertOnlyTables::guarded(), array_values(array_unique($matches[1])));

        foreach (self::CHECKS as $check) {
            $this->assertStringContainsString("CONSTRAINT_NAME = '{$check}'", $sql, 'each check is added only when it is not there yet');
            $this->assertStringContainsString("ADD CONSTRAINT {$check} CHECK", $sql);
        }

        $this->assertStringNotContainsStringIgnoringCase('DELIMITER', preg_replace('/^--.*$/m', '', $sql) ?? $sql, 'the mysql client\'s DELIMITER command is not SQL');
        $this->assertDoesNotMatchRegularExpression('/\b(?:BEFORE|AFTER)\s+INSERT\b|\bINSERT\s+INTO\b/i', preg_replace('/^--.*$/m', '', $sql) ?? $sql, 'the pack never refuses or touches an insert');
    }

    public function test_applying_the_pack_installs_every_trigger_and_check(): void
    {
        $this->requireMysqlFamily();
        $this->applyThePack();

        $triggers = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::raw('DATABASE()'))->pluck('TRIGGER_NAME')->map(static fn (mixed $name): string => (string) $name)->all();
        $checks = DB::table('information_schema.TABLE_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', DB::raw('DATABASE()'))->where('CONSTRAINT_TYPE', 'CHECK')->pluck('CONSTRAINT_NAME')->map(static fn (mixed $name): string => (string) $name)->all();

        foreach (self::triggers() as $trigger) {
            $this->assertContains($trigger, $triggers);
        }

        foreach (self::CHECKS as $check) {
            $this->assertContains($check, $checks);
        }

        // Again: nothing doubles and nothing fails.
        $this->applyThePack();
        $checksAgain = DB::table('information_schema.TABLE_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', DB::raw('DATABASE()'))->where('CONSTRAINT_TYPE', 'CHECK')->count();
        $this->assertSame(count($checks), $checksAgain);
    }

    public function test_a_raw_update_or_delete_of_the_ledger_is_refused(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->applyThePack();

        $entries = DB::table('ledger_entries')->orderBy('id')->get()->all();
        $lines = DB::table('ledger_lines')->orderBy('id')->get()->all();

        $this->assertRefused(fn () => DB::update('update ledger_entries set memo = ? where id = ?', ['changed', 2]), 'insert-only');
        $this->assertRefused(fn () => DB::delete('delete from ledger_entries where id = ?', [112]), 'insert-only');
        $this->assertRefused(fn () => DB::update('update ledger_lines set amount_minor = amount_minor + 1'), 'insert-only');
        $this->assertRefused(fn () => DB::delete('delete from ledger_lines where entry_id = ?', [2]), 'insert-only');

        $this->assertEquals($entries, DB::table('ledger_entries')->orderBy('id')->get()->all());
        $this->assertEquals($lines, DB::table('ledger_lines')->orderBy('id')->get()->all());

        // Adding is untouched.
        $entry = DB::table('ledger_entries')->insertGetId([
            'number' => 'J-9001', 'entry_date' => '2027-01-31', 'kind' => 'journal', 'source_type' => 'journal_draft', 'source_id' => 999,
            'source_event' => 'posted', 'memo' => 'After the pack', 'reverses_entry_id' => null, 'posted_at' => '2027-01-31 12:00:00',
            'posted_by' => 1, 'fingerprint' => str_repeat('c', 64),
        ]);
        DB::table('ledger_lines')->insert([
            ['entry_id' => $entry, 'line_no' => 1, 'account_id' => 1, 'amount_minor' => 100, 'contact_id' => null, 'memo' => null, 'entry_date' => '2027-01-31'],
            ['entry_id' => $entry, 'line_no' => 2, 'account_id' => 2, 'amount_minor' => -100, 'contact_id' => null, 'memo' => null, 'entry_date' => '2027-01-31'],
        ]);
        $this->assertSame(113, DB::table('ledger_entries')->count());
    }

    public function test_a_line_of_zero_is_refused(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->applyThePack();

        $this->assertRefused(fn () => DB::table('ledger_lines')->insert([
            'entry_id' => 2, 'line_no' => 9, 'account_id' => 1, 'amount_minor' => 0, 'contact_id' => null, 'memo' => null, 'entry_date' => '2026-01-02',
        ]), 'ledger_lines_amount_not_zero');

        // One cent either way is a line.
        DB::table('ledger_lines')->insert(['entry_id' => 2, 'line_no' => 9, 'account_id' => 1, 'amount_minor' => -1, 'contact_id' => null, 'memo' => null, 'entry_date' => '2026-01-02']);
        $this->assertSame(1, DB::table('ledger_lines')->where('amount_minor', -1)->count());
    }

    /** @return array<string, array{string}> */
    public static function badCodes(): array
    {
        return [
            'letters' => ['10A0'],
            'two digits' => ['12'],
            'a space' => ['10 0'],
            'a sign' => ['-100'],
            'empty' => [''],
        ];
    }

    #[DataProvider('badCodes')]
    public function test_an_account_code_that_is_not_3_to_6_digits_is_refused(string $code): void
    {
        $this->requireMysqlFamily();
        $this->applyThePack();

        $this->assertRefused(fn () => $this->anAccount($code), 'ledger_accounts_code_digits');
        $this->assertSame(0, DB::table('ledger_accounts')->count());

        $this->anAccount('100');
        $this->anAccount('999999');
        $this->assertSame(2, DB::table('ledger_accounts')->count());
    }

    public function test_the_pack_cannot_be_added_over_a_row_that_breaks_a_check(): void
    {
        $this->requireMysqlFamily();
        $this->anAccount('ABC');

        [$exit, $output] = $this->artisanRun('anvil:guards:apply');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('0002_ledger_checks.sql', $output);
    }

    /** @return list<string> the triggers the pack makes: two for each guarded table of the one list */
    private static function triggers(): array
    {
        $triggers = [];

        foreach (InsertOnlyTables::guarded() as $table) {
            $triggers[] = "{$table}_no_update";
            $triggers[] = "{$table}_no_delete";
        }

        return $triggers;
    }

    private function applyThePack(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:guards:apply');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('0001_ledger_insert_only.sql', $output);
        $this->assertStringContainsString('0002_ledger_checks.sql', $output);
    }

    private function anAccount(string $code): void
    {
        DB::table('ledger_accounts')->insert([
            'code' => $code, 'name' => 'Test '.$code, 'type' => 'asset', 'subtype' => 'bank', 'contra' => false, 'role' => null,
            'description' => null, 'retired_at' => null, 'created_at' => '2026-12-31 12:00:00', 'updated_at' => '2026-12-31 12:00:00',
        ]);
    }

    private function assertRefused(callable $write, string $because): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertStringContainsString($because, $e->getMessage());

            return;
        }

        $this->fail("The database should have refused this ({$because}).");
    }
}
