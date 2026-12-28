<?php

namespace Tests\Feature\Recurring;

use App\Ledger\InsertOnlyTables;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesScheduleRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The guard pack's files for schedules (database/guards/{mysql,mariadb}, files
 * 0012 and 0013): triggers that refuse any UPDATE or DELETE on the answers, and
 * fifteen CHECK constraints. The tests that apply it need MySQL or MariaDB and
 * are skipped on SQLite, which has no pack; what the files say is checked on
 * every engine, and so is each check's expression, asked of sound and of wrong
 * rows as a query. That the pack's triggers are exactly those of the one list is
 * LedgerGuardPackTest's.
 */
class SchedulesGuardPackTest extends TestCase
{
    use RunsOnEngines;
    use WritesScheduleRows;
    use WritesTheLarkspurLedger;

    private const TRIGGERS_FILE = '0012_schedules_insert_only.sql';

    private const CHECKS_FILE = '0013_schedules_checks.sql';

    /**
     * Each constraint => its table, and rows it refuses: changes to the table's
     * first row (a bill's schedule with a last date, its line, its first answer).
     * "account" and "contact" are ids that are there.
     */
    private const CHECKS = [
        'schedules_kind_known' => ['schedules', [['kind' => 'transfer', 'last_date' => null]]],
        'schedules_contact_fits_kind' => ['schedules', [['contact_id' => null], ['kind' => 'invoice', 'contact_id' => null], ['kind' => 'journal']]],
        'schedules_paid_from_fits_kind' => ['schedules', [['account_id' => 'account'], ['method' => 'card'], ['kind' => 'expense']]],
        'schedules_every_above_zero' => ['schedules', [['every' => 0]]],
        'schedules_unit_known' => ['schedules', [['unit' => 'day']]],
        'schedules_last_date_not_before_first' => ['schedules', [['last_date' => '2027-01-30']]],
        'schedules_times_above_zero' => ['schedules', [['times' => 0, 'last_date' => null]]],
        'schedules_one_end' => ['schedules', [['times' => 3]]],
        'schedules_version_above_zero' => ['schedules', [['version' => 0]]],
        'schedule_lines_amount_not_zero' => ['schedule_lines', [['amount_minor' => 0]]],
        'schedule_lines_quantity_above_zero' => ['schedule_lines', [['quantity' => '0.0000'], ['quantity' => '-1.0000']]],
        'schedule_occurrences_answer_known' => ['schedule_occurrences', [['answer' => 'late']]],
        'schedule_occurrences_attempt_above_zero' => ['schedule_occurrences', [['attempt' => 0]]],
        'schedule_occurrences_document_unless_skipped' => ['schedule_occurrences', [
            ['document_type' => null, 'document_id' => null], ['document_id' => null], ['answer' => 'linked', 'document_type' => null], ['answer' => 'skipped'], ['answer' => 'skipped', 'document_type' => null],
        ]],
        'schedule_occurrences_document_type_known' => ['schedule_occurrences', [['document_type' => 'invoice']]],
    ];

    /** Rows every check takes, as changes to the first row, beside the rows the books hold. */
    private const KEPT = [
        'schedules' => [
            ['last_date' => '2027-01-31'], ['last_date' => null, 'times' => 1], ['kind' => 'invoice'], ['kind' => 'journal', 'contact_id' => null],
            ['kind' => 'expense', 'account_id' => 'account'], ['kind' => 'expense', 'account_id' => 'account', 'contact_id' => null, 'method' => 'card'],
        ],
        'schedule_lines' => [['amount_minor' => -1], ['amount_minor' => null, 'quantity' => '0.0001']],
        'schedule_occurrences' => [['answer' => 'linked', 'document_type' => 'expense'], ['answer' => 'skipped', 'document_type' => null, 'document_id' => null], ['document_type' => 'journal_draft'], ['document_type' => 'invoice_draft']],
    ];

    /** What keeps a new row clear of the tables' own keys. */
    private const FREE = ['schedules' => ['form_key' => null], 'schedule_lines' => ['line_no' => 9], 'schedule_occurrences' => ['due_date' => '2027-03-31']];

    /** @return array<string, array{string, string}> each engine, and the other */
    public static function engines(): array
    {
        return ['mysql' => ['mysql', 'mariadb'], 'mariadb' => ['mariadb', 'mysql']];
    }

    #[DataProvider('engines')]
    public function test_each_pack_holds_the_triggers_and_checks_of_schedules(string $engine, string $other): void
    {
        $triggers = (string) file_get_contents(database_path("guards/{$engine}/".self::TRIGGERS_FILE));
        $checks = (string) file_get_contents(database_path("guards/{$engine}/".self::CHECKS_FILE));
        $this->assertTrue(InsertOnlyTables::TABLES['schedule_occurrences']['guarded']);

        foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $name => $event) {
            $this->assertStringContainsString("DROP TRIGGER IF EXISTS schedule_occurrences_no_{$name};", $triggers);
            $this->assertStringContainsString("CREATE TRIGGER schedule_occurrences_no_{$name} BEFORE {$event} ON schedule_occurrences FOR EACH ROW", $triggers);
        }

        $this->assertSame(2, substr_count($triggers, 'CREATE TRIGGER'), 'two triggers, no more');

        foreach (self::CHECKS as $check => [$table]) {
            $this->assertStringContainsString("TABLE_NAME = '{$table}'\n          AND CONSTRAINT_NAME = '{$check}'", $checks, 'each check is added only when it is not there yet');
            $this->assertStringContainsString("ALTER TABLE {$table} ADD CONSTRAINT {$check} CHECK (", $checks);
            $this->assertStringContainsString("--   {$check} ", $checks, 'the file says what it is for');
            $this->assertLessThanOrEqual(64, strlen($check), 'an engine\'s longest name');
        }

        $this->assertSame(count(self::CHECKS), substr_count($checks, 'ADD CONSTRAINT'), 'fifteen checks, no more');

        // Every message fits SIGNAL's 128 characters.
        $this->assertSame(2, preg_match_all("/MESSAGE_TEXT = '((?:[^']|'')*)';/", $triggers, $messages));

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
        $this->writeScheduleRows();
        $checks = (string) file_get_contents(database_path("guards/{$engine}/".self::CHECKS_FILE));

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

    public function test_a_raw_update_or_delete_of_an_answer_is_refused_and_a_schedule_changes_as_before(): void
    {
        $this->booksWithThePack();
        $before = DB::table('schedule_occurrences')->orderBy('id')->get()->all();
        $id = (int) DB::table('schedule_occurrences')->value('id');

        $this->assertRefused(fn () => DB::update('update schedule_occurrences set id = id where id = ?', [$id]), 'insert-only');
        $this->assertRefused(fn () => DB::delete('delete from schedule_occurrences where id = ?', [$id]), 'insert-only');
        $this->assertEquals($before, DB::table('schedule_occurrences')->orderBy('id')->get()->all());

        $this->assertSame(4, DB::table('schedules')->update(['name' => 'Renamed']));
        $this->assertSame(5, DB::table('schedule_lines')->delete());
    }

    public function test_each_check_refuses_what_it_says_and_a_row_that_keeps_them_goes_in(): void
    {
        $this->booksWithThePack();

        foreach (self::CHECKS as $check => [$table, $wrong]) {
            foreach ($wrong as $changes) {
                // A kind there is none of fits no kind's contact either, and the engine names one of the two.
                $this->assertRefused(fn () => DB::table($table)->insert($this->rowOf($table, $changes)), $check === 'schedules_kind_known' ? 'schedules_' : $check, $check.' '.json_encode($changes));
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

    /**
     * The table's first row as a new one, with some columns changed.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function rowOf(string $table, array $changes): array
    {
        $account = DB::table('ledger_accounts')->where('code', '2010')->value('id');

        return array_merge(
            array_diff_key((array) DB::table($table)->orderBy('id')->first(), ['id' => true]),
            self::FREE[$table],
            array_map(static fn (mixed $value): mixed => $value === 'account' ? $account : $value, $changes),
        );
    }

    /** The books' rows, and the pack applied twice: each file can run again without harm. */
    private function booksWithThePack(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->writeScheduleRows();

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
