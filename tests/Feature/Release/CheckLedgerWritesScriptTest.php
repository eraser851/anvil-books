<?php

namespace Tests\Feature\Release;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * scripts/check-ledger-writes.php: no product or package code changes or
 * deletes a row of an insert-only table (ledger_entries, ledger_lines,
 * lock_changes, activity_history), whether through DB::table(), a model's
 * queries or SQL in a string. Each test writes a small application folder in
 * the test's own data folder and runs the script on it as a separate PHP
 * process, as CI does.
 */
class CheckLedgerWritesScriptTest extends TestCase
{
    /** @param  list<string>  $arguments */
    private function script(array $arguments = []): ProcessResult
    {
        return Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-ledger-writes.php', '--root', $this->dataDirectory(), ...$arguments]);
    }

    private function file(string $path, string $contents): void
    {
        $full = $this->dataDirectory().'/'.$path;

        if (! is_dir(dirname($full))) {
            mkdir(dirname($full), 0700, true);
        }

        file_put_contents($full, $contents);
    }

    /** A class whose method body is $body; the body starts on line 9. */
    private function phpFile(string $path, string $body): void
    {
        $this->file($path, "<?php\n\nnamespace App;\n\nclass Example\n{\n    public function run(): mixed\n    {\n{$body}\n    }\n}\n");
    }

    /** @return array<string, array{string, string}> */
    public static function writes(): array
    {
        return [
            'an update through DB::table' => ["        return DB::table('ledger_entries')->where('id', 1)->update(['memo' => 'x']);", 'update() on ledger_entries'],
            'a delete in double quotes' => ['        return DB::table("ledger_lines")->delete();', 'delete() on ledger_lines'],
            'a truncate' => ["        DB::table('lock_changes')->truncate();", 'truncate() on lock_changes'],
            'an increment' => ["        DB::connection()->table('ledger_lines')->increment('amount_minor');", 'increment() on ledger_lines'],
            'an upsert' => ["        DB::table('activity_history')->upsert([], ['id']);", 'upsert() on activity_history'],
            'updateOrInsert' => ["        DB::table('ledger_entries')->updateOrInsert(['id' => 1], ['memo' => 'x']);", 'updateOrInsert() on ledger_entries'],
            'from() on a query' => ["        DB::query()->from('ledger_entries')->where('id', 1)->delete();", 'delete() on ledger_entries'],
            'a model query' => ['        LedgerEntry::query()->whereKey(1)->update([\'memo\' => \'x\']);', 'update() on LedgerEntry'],
            'a model by its full name' => ['        \App\Models\LedgerLine::query()->delete();', 'delete() on LedgerLine'],
            'destroy()' => ['        HistoryEntry::destroy(1);', 'destroy() on HistoryEntry'],
            'the base query of a model' => ['        LockChange::query()->toBase()->delete();', 'delete() on LockChange'],
            'SQL that updates' => ["        DB::statement('UPDATE ledger_entries SET memo = 1');", 'SQL that changes or deletes rows of ledger_entries'],
            'SQL that deletes, quoted' => ['        DB::delete(\'delete from `ledger_lines` where id = ?\', [1]);', 'SQL that changes or deletes rows of ledger_lines'],
            'SQL that truncates' => ["        DB::unprepared('truncate table lock_changes');", 'SQL that changes or deletes rows of lock_changes'],
            'SQL in a string with a variable' => ['        DB::update("update activity_history set action = {$action}");', 'SQL that changes or deletes rows of activity_history'],
        ];
    }

    #[DataProvider('writes')]
    public function test_a_change_or_delete_of_an_insert_only_table_fails_and_the_line_is_named(string $line, string $shown): void
    {
        $this->phpFile('app/Example.php', $line);

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('app/Example.php:9: ', $result->output());
        $this->assertStringContainsString($shown, $result->output());
        $this->assertStringContainsString('FAIL: 1 change or delete of an insert-only table', $result->output());
    }

    public function test_a_change_or_delete_of_each_of_the_five_tables_of_expenses_is_named(): void
    {
        $tables = ['expenses' => 'Expense', 'expense_lines' => 'ExpenseLine', 'transfers' => 'Transfer', 'receipts' => 'Receipt', 'receipt_removals' => 'ReceiptRemoval'];
        $lines = [];

        foreach ($tables as $table => $model) {
            $lines[] = "        DB::table('{$table}')->where('id', 1)->update(['id' => 2]);";
            $lines[] = "        {$model}::query()->whereKey(1)->delete();";
        }

        $this->phpFile('app/Example.php', implode("\n", $lines));
        $result = $this->script();
        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $line = 9;

        foreach ($tables as $table => $model) {
            $this->assertStringContainsString('app/Example.php:'.$line++.": update() on {$table},", $result->output());
            $this->assertStringContainsString('app/Example.php:'.$line++.": delete() on {$model},", $result->output());
        }

        $this->assertStringContainsString('FAIL: 10 changes or deletes of an insert-only table', $result->output());
    }

    public function test_a_change_or_delete_of_each_of_the_thirteen_tables_of_the_banks_side_is_named(): void
    {
        $tables = [
            'bank_starts' => 'BankStart',
            'bank_start_items' => 'BankStartItem',
            'bank_start_removals' => 'BankStartRemoval',
            'bank_imports' => 'BankImport',
            'bank_import_removals' => 'BankImportRemoval',
            'bank_lines' => 'BankLine',
            'bank_matches' => 'BankMatch',
            'bank_match_lines' => 'BankMatchLine',
            'bank_match_removals' => 'BankMatchRemoval',
            'reconciliations' => 'Reconciliation',
            'reconciliation_undos' => 'ReconciliationUndo',
            'deposits' => 'Deposit',
            'deposit_lines' => 'DepositLine',
        ];
        $lines = [];

        foreach ($tables as $table => $model) {
            $lines[] = "        DB::table('{$table}')->where('id', 1)->update(['id' => 2]);";
            $lines[] = "        {$model}::query()->whereKey(1)->delete();";
        }

        $this->phpFile('app/Example.php', implode("\n", $lines));
        $result = $this->script();
        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $line = 9;

        foreach ($tables as $table => $model) {
            $this->assertStringContainsString('app/Example.php:'.$line++.": update() on {$table},", $result->output());
            $this->assertStringContainsString('app/Example.php:'.$line++.": delete() on {$model},", $result->output());
        }

        $this->assertStringContainsString('FAIL: 26 changes or deletes of an insert-only table', $result->output());
    }

    public function test_a_change_or_delete_of_each_of_the_eight_tables_of_bills_is_named(): void
    {
        $tables = [
            'vendor_bills' => 'VendorBill',
            'vendor_bill_lines' => 'VendorBillLine',
            'vendor_credits' => 'VendorCredit',
            'vendor_credit_lines' => 'VendorCreditLine',
            'bill_payments' => 'BillPayment',
            'bill_applications' => 'BillApplication',
            'vendor_credit_refunds' => 'VendorCreditRefund',
            'vendor_credit_draws' => 'VendorCreditDraw',
        ];
        $lines = [];

        foreach ($tables as $table => $model) {
            $lines[] = "        DB::table('{$table}')->where('id', 1)->update(['id' => 2]);";
            $lines[] = "        {$model}::query()->whereKey(1)->delete();";
        }

        $this->phpFile('app/Example.php', implode("\n", $lines));
        $result = $this->script();
        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $line = 9;

        foreach ($tables as $table => $model) {
            $this->assertStringContainsString('app/Example.php:'.$line++.": update() on {$table},", $result->output());
            $this->assertStringContainsString('app/Example.php:'.$line++.": delete() on {$model},", $result->output());
        }

        $this->assertStringContainsString('FAIL: 16 changes or deletes of an insert-only table', $result->output());
    }

    public function test_a_change_or_delete_of_an_answer_to_a_schedules_date_is_named_and_of_a_schedule_is_not(): void
    {
        $this->phpFile('app/Example.php', implode("\n", [
            "        DB::table('schedule_occurrences')->where('id', 1)->update(['id' => 2]);",
            '        ScheduleOccurrence::query()->whereKey(1)->delete();',
            '        ScheduleLine::query()->whereKey(1)->delete();',
            "        DB::table('schedules')->where('id', 1)->update(['id' => 2]);",
        ]));
        $result = $this->script();
        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('app/Example.php:9: update() on schedule_occurrences,', $result->output());
        $this->assertStringContainsString('app/Example.php:10: delete() on ScheduleOccurrence,', $result->output());
        $this->assertStringContainsString('FAIL: 2 changes or deletes of an insert-only table', $result->output());
    }

    public function test_a_change_or_delete_of_an_issued_estimate_or_its_answer_is_named_and_of_its_draft_is_not(): void
    {
        $this->phpFile('app/Example.php', implode("\n", [
            "        DB::table('estimates')->where('id', 1)->update(['id' => 2]);",
            '        EstimateLine::query()->whereKey(1)->delete();',
            '        EstimateDraftLine::query()->whereKey(1)->delete();',
            "        DB::table('estimate_drafts')->where('id', 1)->update(['id' => 2]);",
            "        DB::table('estimate_answers')->where('id', 1)->update(['id' => 2]);",
            "        DB::table('estimate_invoicings')->where('id', 1)->update(['id' => 2]);",
            '        EstimateAnswer::query()->whereKey(1)->delete();',
        ]));
        $result = $this->script();
        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('app/Example.php:9: update() on estimates,', $result->output());
        $this->assertStringContainsString('app/Example.php:10: delete() on EstimateLine,', $result->output());
        $this->assertStringContainsString('app/Example.php:13: update() on estimate_answers,', $result->output());
        $this->assertStringContainsString('app/Example.php:14: update() on estimate_invoicings,', $result->output());
        $this->assertStringContainsString('app/Example.php:15: delete() on EstimateAnswer,', $result->output());
        $this->assertStringContainsString('FAIL: 5 changes or deletes of an insert-only table', $result->output());
    }

    public function test_a_statement_over_several_lines_is_read_whole_and_named_by_its_first_line(): void
    {
        $this->phpFile('app/Example.php', implode("\n", [
            "        \$rows = DB::table('ledger_lines')",
            "            ->where(function (\$query) { \$query->where('entry_id', 1); })",
            "            ->where('line_no', 2)",
            '            ->delete();',
            '',
            '        return $rows;',
        ]));

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('app/Example.php:9: delete() on ledger_lines', $result->output());
    }

    public function test_reading_adding_creating_and_dropping_the_tables_pass(): void
    {
        $this->phpFile('app/Example.php', implode("\n", [
            "        \$a = DB::table('ledger_entries')->where('id', 1)->first();",
            "        DB::table('ledger_lines')->insert(['entry_id' => 1]);",
            '        $entry = LedgerEntry::query()->create([\'number\' => \'J-0001\']);',
            '        $entry->lines()->create([\'line_no\' => 1]);',
            "        \$b = DB::table('ledger_lines')->sum('amount_minor');",
            "        DB::table('contacts')->where('id', 1)->update(['name' => 'x']);",
            "        DB::table('journal_drafts')->where('id', 1)->delete();",
            '        JournalDraft::query()->whereKey(1)->update([\'memo\' => \'x\']);',
            "        \$c = 'ledger_entries';",
            '        $d->update([\'x\' => 1]);',
            "        \$e = DB::select('select * from ledger_entries where id = ?', [1]);",
            '',
            '        return [$a, $b, $c, $d, $e];',
        ]));
        $this->file('database/migrations/2026_12_18_100300_create_ledger_entries_table.php', "<?php\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::create('ledger_entries', function (Blueprint \$table) {\n            \$table->id();\n        });\n    }\n\n    public function down(): void\n    {\n        Schema::dropIfExists('ledger_entries');\n    }\n};\n");

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 2 files checked', $result->output());
    }

    public function test_a_write_in_a_comment_is_not_a_write(): void
    {
        $this->phpFile('app/Example.php', "        // DB::table('ledger_entries')->update([]) is never done.\n        /* LedgerLine::query()->delete(); UPDATE ledger_lines SET x = 1 */\n        return 1;");

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 1 files checked', $result->output());
    }

    public function test_a_statement_can_be_allowed_with_a_reason_and_is_listed(): void
    {
        $this->phpFile('app/Example.php', "        // ledger-write-ok: a reason a reviewer agreed to\n        DB::table('ledger_lines')->delete();\n\n        return DB::table('lock_changes')->truncate(); // ledger-write-ok: another reason");

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('NOTE: app/Example.php:10: allowed: a reason a reviewer agreed to', $result->output());
        $this->assertStringContainsString('NOTE: app/Example.php:12: allowed: another reason', $result->output());
        $this->assertStringContainsString('2 allowed with a reason', $result->output());
    }

    public function test_an_allowance_needs_a_reason_and_must_be_used(): void
    {
        $this->phpFile('app/Example.php', "        DB::table('ledger_lines')->delete(); // ledger-write-ok:\n\n        // ledger-write-ok: nothing on the next line writes\n        return 1;");

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('app/Example.php:9: "ledger-write-ok:" needs a reason after it', $result->output());
        $this->assertStringContainsString('app/Example.php:11: "ledger-write-ok:" allows nothing', $result->output());
    }

    public function test_package_code_seeders_and_routes_are_read_and_tests_are_not(): void
    {
        $this->phpFile('packages/platform/src/Thing.php', "        DB::table('ledger_entries')->delete();");
        $this->phpFile('database/seeders/Seeder.php', "        DB::table('ledger_lines')->truncate();");
        $this->file('routes/web.php', "<?php\n\nRoute::get('/', fn () => DB::table('activity_history')->delete());\n");
        $this->phpFile('tests/Feature/ExampleTest.php', "        DB::table('ledger_entries')->delete();");
        $this->phpFile('vendor/someone/thing/src/Thing.php', "        DB::table('ledger_entries')->delete();");

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('packages/platform/src/Thing.php:9: ', $result->output());
        $this->assertStringContainsString('database/seeders/Seeder.php:9: ', $result->output());
        $this->assertStringContainsString('routes/web.php:3: ', $result->output());
        $this->assertStringNotContainsString('tests/', $result->output());
        $this->assertStringNotContainsString('vendor/', $result->output());
        $this->assertStringContainsString('FAIL: 3 changes', $result->output());
    }

    public function test_a_folder_with_nothing_to_check_and_an_unknown_option_are_usage_errors(): void
    {
        $this->assertSame(2, $this->script()->exitCode());
        $this->assertSame(2, $this->script(['--nope'])->exitCode());
    }

    public function test_this_repository_passes(): void
    {
        $result = Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-ledger-writes.php']);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: ', $result->output());
    }

    public function test_the_local_ci_scripts_run_it(): void
    {
        foreach (['scripts/ci-local.sh', 'scripts/ci-local.ps1'] as $file) {
            $this->assertStringContainsString('scripts/check-ledger-writes.php', (string) file_get_contents(base_path($file)), $file.' does not run the ledger writes check');
        }
    }
}
