<?php

namespace Tests\Feature\Estimates;

use App\Ledger\InsertOnlyTables;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesEstimateRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The guard pack's files for estimates (database/guards/{mysql,mariadb}, files
 * 0014 to 0017): triggers that refuse any UPDATE or DELETE on issued
 * estimates, their lines, the answers to them and their lines copied to
 * invoices, and ten CHECK constraints. The tests that apply it need
 * MySQL or MariaDB and are skipped on SQLite, which has no pack; what the files
 * say is checked on every engine, and so is each check's expression, asked of
 * sound and of wrong rows as a query. That the pack's triggers are exactly
 * those of the one list is LedgerGuardPackTest's.
 */
class EstimatesGuardPackTest extends TestCase
{
    use RunsOnEngines;
    use WritesEstimateRows;
    use WritesTheLarkspurLedger;

    private const TRIGGERS_FILE = '0014_estimates_insert_only.sql';

    private const CHECKS_FILE = '0015_estimates_checks.sql';

    /** The answers' file, which holds both: two triggers and one check. */
    private const ANSWERS_FILE = '0016_estimate_answers.sql';

    /** The file of the lines copied to invoices: two triggers and one check. */
    private const INVOICINGS_FILE = '0017_estimate_invoicings.sql';

    /** Each constraint => its table, and rows it refuses: changes to the table's first row, each breaking this check alone. */
    private const CHECKS = [
        'estimates_good_until_not_before_date' => ['estimates', [['good_until' => '2027-05-19']]],
        'estimates_total_above_zero' => ['estimates', [['subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0]]],
        'estimates_total_is_subtotal_and_tax' => ['estimates', [['total_minor' => 49121]]],
        'estimates_exempt_charges_no_tax' => ['estimates', [['tax_exempt' => true]]],
        'estimates_tax_has_a_rate' => ['estimates', [['tax_rate_millionths' => null]]],
        'estimate_lines_quantity_above_zero' => ['estimate_lines', [['quantity' => '0.0000'], ['quantity' => '-1.0000']]],
        'estimate_lines_amount_not_zero' => ['estimate_lines', [['amount_minor' => 0]]],
        'estimate_drafts_version_above_zero' => ['estimate_drafts', [['version' => 0]]],
        'estimate_answers_answer_known' => ['estimate_answers', [['answer' => 'maybe'], ['answer' => '']]],
        'estimate_invoicings_place_above_zero' => ['estimate_invoicings', [['draft_line_no' => 0]]],
    ];

    /** Rows every check takes, as changes to the first row, beside the rows the books hold. */
    private const KEPT = [
        'estimates' => [['good_until' => '2027-05-20'], ['good_until' => null], ['tax_exempt' => true, 'tax_minor' => 0, 'total_minor' => 48000], ['tax_rate_millionths' => null, 'tax_minor' => 0, 'total_minor' => 48000]],
        'estimate_lines' => [['quantity' => '0.0001'], ['amount_minor' => -1]],
        'estimate_drafts' => [['version' => 1]],
        'estimate_answers' => [['answer' => 'accepted'], ['answer' => 'declined'], ['answer' => 'withdrawn']],
        'estimate_invoicings' => [['draft_line_no' => 1], ['draft_line_no' => 200]],
    ];

    /** What keeps a new row clear of the tables' own keys. */
    private const FREE = ['estimates' => ['number' => 'EST-0009'], 'estimate_lines' => ['line_no' => 9], 'estimate_drafts' => ['form_key' => null, 'issued_estimate_id' => null], 'estimate_answers' => ['request_key' => 'ffffffffffffffffffffffffffffffff'], 'estimate_invoicings' => ['request_key' => 'ffffffffffffffffffffffffffffffff']];

    #[TestWith(['mysql', 'mariadb'])]
    #[TestWith(['mariadb', 'mysql'])]
    public function test_each_pack_holds_the_triggers_and_checks_of_estimates(string $engine, string $other): void
    {
        $answers = $this->guardFile($engine, self::ANSWERS_FILE).$this->guardFile($engine, self::INVOICINGS_FILE);
        $triggers = $this->guardFile($engine, self::TRIGGERS_FILE).$answers;
        $checks = $this->checksOf($engine);

        foreach (InsertOnlyTables::TABLES as $table => ['guarded' => $guarded]) {
            if (! str_starts_with($table, 'estimate')) {
                continue;
            }

            $this->assertTrue($guarded, $table);

            foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $name => $event) {
                $this->assertStringContainsString("DROP TRIGGER IF EXISTS {$table}_no_{$name};", $triggers);
                $this->assertStringContainsString("CREATE TRIGGER {$table}_no_{$name} BEFORE {$event} ON {$table} FOR EACH ROW", $triggers);
            }
        }

        $this->assertSame([8, 4], [substr_count($triggers, 'CREATE TRIGGER'), substr_count($answers, 'CREATE TRIGGER')], 'eight triggers, no more');
        $this->assertSame(8, preg_match_all("/MESSAGE_TEXT = '((?:[^']|'')*)';/", $triggers, $messages));

        foreach ($messages[1] as $message) {
            $this->assertLessThanOrEqual(128, mb_strlen($message), 'SIGNAL takes 128 characters: '.$message);
        }

        foreach (self::CHECKS as $check => [$table]) {
            $this->assertStringContainsString("TABLE_NAME = '{$table}'\n          AND CONSTRAINT_NAME = '{$check}'", $checks, 'each check is added only when it is not there yet');
            $this->assertStringContainsString("ALTER TABLE {$table} ADD CONSTRAINT {$check} CHECK (", $checks);
            $this->assertStringContainsString("--   {$check} ", $checks, 'the file says what it is for');
            $this->assertLessThanOrEqual(64, strlen($check), 'an engine\'s longest name');
        }

        $this->assertSame(count(self::CHECKS), substr_count($checks, 'ADD CONSTRAINT'), 'ten checks, no more');

        // The two engines' files differ only in the engine's name on their first line.
        foreach ([self::TRIGGERS_FILE, self::CHECKS_FILE, self::ANSWERS_FILE, self::INVOICINGS_FILE] as $file) {
            $this->assertSame(array_slice(file(database_path("guards/{$engine}/{$file}")) ?: [], 1), array_slice(file(database_path("guards/{$other}/{$file}")) ?: [], 1), $file);
        }
    }

    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function test_what_each_check_says_holds_for_sound_rows_and_not_for_the_wrong_ones(string $engine): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeEstimateRows();
        $checks = $this->checksOf($engine);

        // The pack is not applied here, so this runs on SQLite too: each expression is asked of the rows as a query.
        foreach (self::CHECKS as $check => [$table, $wrong]) {
            $this->assertSame(1, preg_match("/ADD CONSTRAINT {$check} CHECK \\((.+)\\)',$/m", $checks, $found), $check);
            $broken = 'not ('.str_replace("''", "'", $found[1]).')';
            $this->assertSame(0, DB::table($table)->whereRaw($broken)->count(), "{$check}: the rows as they are");

            foreach ([1 => $wrong, 0 => self::KEPT[$table]] as $count => $rows) {
                foreach ($rows as $changes) {
                    DB::beginTransaction();
                    DB::table($table)->insert($this->rowOf($table, $changes));
                    $this->assertSame($count, DB::table($table)->whereRaw($broken)->count(), $check.' '.json_encode($changes));
                    DB::rollBack();
                }
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function insertOnly(): array
    {
        return ['estimates' => ['estimates'], 'their lines' => ['estimate_lines'], 'the answers' => ['estimate_answers'], 'the lines copied' => ['estimate_invoicings']];
    }

    #[DataProvider('insertOnly')]
    public function test_a_raw_update_or_delete_of_what_was_issued_or_answered_is_refused_and_a_draft_changes_as_before(string $table): void
    {
        $this->booksWithThePack();
        $before = DB::table($table)->orderBy('id')->get()->all();
        $this->assertRefused(fn () => DB::update("update {$table} set id = id"), 'insert-only');
        $this->assertRefused(fn () => DB::delete("delete from {$table}"), 'insert-only');
        $this->assertEquals($before, DB::table($table)->orderBy('id')->get()->all());
        $this->assertSame(4, DB::table('estimate_drafts')->update(['notes' => 'Changed']));
        $this->assertSame(4, DB::table('estimate_draft_lines')->delete());
    }

    public function test_each_check_refuses_what_it_says_and_a_row_that_keeps_them_goes_in(): void
    {
        $this->booksWithThePack();

        foreach (self::CHECKS as $check => [$table, $wrong]) {
            foreach ($wrong as $changes) {
                $this->assertRefused(fn () => DB::table($table)->insert($this->rowOf($table, $changes)), $check);
            }
        }

        foreach (self::KEPT as $table => $rows) {
            foreach ($rows as $changes) {
                DB::beginTransaction();
                $this->assertTrue(DB::table($table)->insert($this->rowOf($table, $changes)), $table);
                DB::rollBack();
            }
        }
    }

    private function guardFile(string $engine, string $file): string
    {
        return (string) file_get_contents(database_path("guards/{$engine}/{$file}"));
    }

    /** The files that add constraints. */
    private function checksOf(string $engine): string
    {
        return $this->guardFile($engine, self::CHECKS_FILE).$this->guardFile($engine, self::ANSWERS_FILE).$this->guardFile($engine, self::INVOICINGS_FILE);
    }

    /**
     * The table's first row as a new one, with some columns changed.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function rowOf(string $table, array $changes): array
    {
        return array_merge(array_diff_key((array) DB::table($table)->orderBy('id')->first(), ['id' => true]), self::FREE[$table], $changes);
    }

    /** The books' rows, and the pack applied twice: each file can run again without harm. */
    private function booksWithThePack(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->writeEstimateRows();

        foreach (['first', 'second'] as $time) {
            [$exit, $output] = $this->artisanRun('anvil:guards:apply');
            $this->assertSame(0, $exit, "{$time} time: {$output}");
            $this->assertStringContainsString(self::TRIGGERS_FILE, $output);
            $this->assertStringContainsString(self::CHECKS_FILE, $output);
            $this->assertStringContainsString(self::ANSWERS_FILE, $output);
            $this->assertStringContainsString(self::INVOICINGS_FILE, $output);
        }
    }

    private function assertRefused(callable $write, string $because): void
    {
        try {
            $write();
        } catch (PDOException $e) {
            $this->assertStringContainsString($because, $e->getMessage());

            return;
        }

        $this->fail("The database should have refused this ({$because}).");
    }
}
