<?php

namespace Tests\Feature\Invoicing;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesInvoicingRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * Invoicing's half of the guard pack (database/guards/{mysql,mariadb}, files
 * 0003 to 0005): triggers that refuse any UPDATE or DELETE on the nine
 * insert-only document tables and the two settlement records added with
 * payments (an "Apply credit" form, what a refund drew from), and four CHECK
 * constraints (a sales tax rate from 1 to 999,999 millionths; an issued
 * invoice's or credit note's line not zero; a payment above zero). The tests that apply it need MySQL or MariaDB
 * and are skipped on SQLite, which has no pack; what the files say is checked
 * on every engine. The ledger's own half is LedgerGuardPackTest's, which also
 * checks that the pack's triggers are exactly those of the one list.
 */
class InvoicingGuardPackTest extends TestCase
{
    use RunsOnEngines;
    use WritesInvoicingRows;
    use WritesTheLarkspurLedger;

    /** Each file of insert-only triggers => the tables it guards. */
    private const TRIGGER_FILES = [
        '0003_invoicing_insert_only.sql' => ['invoices', 'invoice_lines', 'credit_notes', 'credit_note_lines', 'customer_payments', 'customer_refunds', 'write_offs', 'applications', 'voids'],
        '0005_settlement_records_insert_only.sql' => ['credit_applications', 'refund_draws'],
    ];

    private const TABLES = ['invoices', 'invoice_lines', 'credit_notes', 'credit_note_lines', 'customer_payments', 'customer_refunds', 'write_offs', 'applications', 'voids', 'credit_applications', 'refund_draws'];

    private const CHECKS = [
        'sales_tax_rates_rate_range' => 'sales_tax_rates',
        'invoice_lines_amount_not_zero' => 'invoice_lines',
        'credit_note_lines_amount_not_zero' => 'credit_note_lines',
        'customer_payments_amount_above_zero' => 'customer_payments',
    ];

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'mariadb' => ['mariadb']];
    }

    #[DataProvider('engines')]
    public function test_each_pack_holds_invoicings_triggers_and_checks(string $engine): void
    {
        $checks = (string) file_get_contents(database_path("guards/{$engine}/0004_invoicing_checks.sql"));
        $triggers = '';

        foreach (self::TRIGGER_FILES as $file => $tables) {
            $sql = (string) file_get_contents(database_path("guards/{$engine}/{$file}"));
            $triggers .= $sql;

            foreach ($tables as $table) {
                foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $name => $event) {
                    $this->assertStringContainsString("DROP TRIGGER IF EXISTS {$table}_no_{$name};", $sql);
                    $this->assertStringContainsString("CREATE TRIGGER {$table}_no_{$name} BEFORE {$event} ON {$table} FOR EACH ROW", $sql);
                }
            }

            preg_match_all('/CREATE TRIGGER (\w+)/', $sql, $made);
            $this->assertCount(2 * count($tables), $made[1], "{$file}: two triggers per table, no more");
        }

        $this->assertSame(self::TABLES, array_merge(...array_values(self::TRIGGER_FILES)));

        foreach (self::CHECKS as $check => $table) {
            $this->assertStringContainsString("TABLE_NAME = '{$table}'\n          AND CONSTRAINT_NAME = '{$check}'", $checks, 'each check is added only when it is not there yet');
            $this->assertStringContainsString("ALTER TABLE {$table} ADD CONSTRAINT {$check} CHECK", $checks);
        }

        // Every message fits SIGNAL's 128 characters.
        preg_match_all("/MESSAGE_TEXT = '((?:[^']|'')*)'/", $triggers, $messages);

        foreach ($messages[1] as $message) {
            $this->assertLessThanOrEqual(128, mb_strlen(str_replace("''", "'", $message)), $message);
        }

        // The two engines' files differ only in the engine's name on their first line.
        $other = $engine === 'mysql' ? 'mariadb' : 'mysql';

        foreach (['0003_invoicing_insert_only.sql', '0004_invoicing_checks.sql', '0005_settlement_records_insert_only.sql'] as $file) {
            $this->assertSame(
                array_slice(file(database_path("guards/{$engine}/{$file}")) ?: [], 1),
                array_slice(file(database_path("guards/{$other}/{$file}")) ?: [], 1),
                $file,
            );
        }
    }

    public function test_a_raw_update_or_delete_of_any_document_table_is_refused_and_inserts_are_not(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();
        $this->applyThePack();

        foreach (self::TABLES as $table) {
            $before = DB::table($table)->orderBy('id')->get()->all();
            $id = (int) DB::table($table)->orderBy('id')->value('id');

            $this->assertRefused(fn () => DB::update("update {$table} set id = id where id = ?", [$id]), 'insert-only', $table);
            $this->assertRefused(fn () => DB::delete("delete from {$table} where id = ?", [$id]), 'insert-only', $table);

            $this->assertEquals($before, DB::table($table)->orderBy('id')->get()->all(), $table);
        }

        // Adding is untouched: a second credit note line.
        $line = (array) DB::table('credit_note_lines')->first();
        DB::table('credit_note_lines')->insert(array_merge(array_diff_key($line, ['id' => true]), ['line_no' => 2]));
        $this->assertSame(2, DB::table('credit_note_lines')->count());
    }

    public function test_the_checks_refuse_a_rate_out_of_range_a_line_of_zero_and_a_payment_not_above_zero(): void
    {
        $this->requireMysqlFamily();
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();
        $this->applyThePack();

        $rate = static fn (int $millionths, string $date): bool => DB::table('sales_tax_rates')->insert(['name' => 'Test', 'rate_millionths' => $millionths, 'starts_on' => $date, 'created_at' => '2027-02-15 12:00:00', 'updated_at' => '2027-02-15 12:00:00']);
        $this->assertRefused(fn () => $rate(0, '2027-03-01'), 'sales_tax_rates_rate_range');
        $this->assertRefused(fn () => $rate(1000000, '2027-03-01'), 'sales_tax_rates_rate_range');
        $rate(1, '2027-03-01');
        $rate(999999, '2027-04-01');

        $invoiceLine = array_diff_key((array) DB::table('invoice_lines')->where('line_no', 1)->first(), ['id' => true]);
        $this->assertRefused(fn () => DB::table('invoice_lines')->insert(['line_no' => 3, 'amount_minor' => 0] + $invoiceLine), 'invoice_lines_amount_not_zero');
        DB::table('invoice_lines')->insert(['line_no' => 3, 'amount_minor' => -6000] + $invoiceLine);

        $creditLine = array_diff_key((array) DB::table('credit_note_lines')->first(), ['id' => true]);
        $this->assertRefused(fn () => DB::table('credit_note_lines')->insert(['line_no' => 2, 'amount_minor' => 0] + $creditLine), 'credit_note_lines_amount_not_zero');

        $payment = array_diff_key((array) DB::table('customer_payments')->first(), ['id' => true]);

        foreach ([0, -1] as $amount) {
            $entry = DB::table('ledger_entries')->insertGetId([
                'number' => 'J-930'.(1 - $amount), 'entry_date' => '2027-02-20', 'kind' => 'customer_payment', 'source_type' => 'customer_payment',
                'source_id' => 90 - $amount, 'source_event' => 'received', 'memo' => 'A test payment', 'reverses_entry_id' => null,
                'posted_at' => '2027-02-20 12:00:00', 'posted_by' => 1, 'fingerprint' => str_repeat('f', 64),
            ]);
            $this->assertRefused(fn () => DB::table('customer_payments')->insert(['amount_minor' => $amount, 'entry_id' => $entry, 'request_key' => str_repeat('c', 31).(1 - $amount)] + $payment), 'customer_payments_amount_above_zero');
        }
    }

    private function applyThePack(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:guards:apply');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('0003_invoicing_insert_only.sql', $output);
        $this->assertStringContainsString('0004_invoicing_checks.sql', $output);
        $this->assertStringContainsString('0005_settlement_records_insert_only.sql', $output);
    }

    private function assertRefused(callable $write, string $because, string $where = ''): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertStringContainsString($because, $e->getMessage(), $where);

            return;
        }

        $this->fail("The database should have refused this ({$because}) {$where}.");
    }
}
