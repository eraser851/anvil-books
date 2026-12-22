<?php

namespace Tests\Feature\Invoicing;

use Anvil\Core\Money;
use Anvil\Platform\Transfer\TableCatalog;
use App\Invoicing\Quantity;
use App\Models\InvoiceDraftLine;
use App\Models\InvoiceLine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesInvoicingRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * Invoicing's tables (the invoicing plan's section K) on whichever engine
 * ANVIL_TEST_DB selects: they take rows as the plan shapes them, their keys
 * refuse what the plan says the database refuses (a number used twice per
 * kind, an entry or a request key named twice, a second void of a document,
 * two rates from one date, a draft issued twice, an application released
 * twice, a delete of anything a row names), quantities come back as the same
 * digits, sums come back exact through brick/math, and no new column name is
 * a word MySQL or MariaDB reserves.
 */
class InvoicingTablesTest extends TestCase
{
    use RunsOnEngines;
    use WritesInvoicingRows;
    use WritesTheLarkspurLedger;

    /** The invoicing plan's tables, and the settings row this build keeps in the database. */
    private const TABLES = [
        'items', 'sales_tax_rates', 'invoicing_settings', 'invoices', 'invoice_lines', 'invoice_drafts', 'invoice_draft_lines',
        'credit_notes', 'credit_note_lines', 'customer_payments', 'customer_refunds', 'write_offs', 'applications', 'voids',
        'credit_applications', 'refund_draws',
    ];

    /**
     * MySQL 8.0's and MariaDB 11.8's reserved words (the ones a column name
     * would have to quote). The schema builder quotes names, but a query
     * written by hand later may not; the business app this plan learned from
     * hit that once. ExpensesTablesTest reads the list too.
     */
    public const RESERVED = [
        'accessible', 'add', 'all', 'alter', 'analyze', 'and', 'as', 'asc', 'asensitive', 'before', 'between', 'bigint', 'binary', 'blob',
        'both', 'by', 'call', 'cascade', 'case', 'change', 'char', 'character', 'check', 'collate', 'column', 'condition', 'constraint',
        'continue', 'convert', 'create', 'cross', 'cube', 'cume_dist', 'current_date', 'current_role', 'current_time', 'current_timestamp',
        'current_user', 'cursor', 'database', 'databases', 'day_hour', 'day_microsecond', 'day_minute', 'day_second', 'dec', 'decimal',
        'declare', 'default', 'delayed', 'delete', 'delete_domain_id', 'dense_rank', 'desc', 'describe', 'deterministic', 'distinct',
        'distinctrow', 'div', 'do_domain_ids', 'double', 'drop', 'dual', 'each', 'else', 'elseif', 'empty', 'enclosed', 'escaped', 'except',
        'exists', 'exit', 'explain', 'false', 'fetch', 'first_value', 'float', 'float4', 'float8', 'for', 'force', 'foreign', 'from',
        'fulltext', 'function', 'general', 'generated', 'get', 'grant', 'group', 'grouping', 'groups', 'having', 'high_priority',
        'hour_microsecond', 'hour_minute', 'hour_second', 'if', 'ignore', 'ignore_domain_ids', 'ignore_server_ids', 'in', 'index', 'infile',
        'inner', 'inout', 'insensitive', 'insert', 'int', 'int1', 'int2', 'int3', 'int4', 'int8', 'integer', 'intersect', 'interval', 'into',
        'io_after_gtids', 'io_before_gtids', 'is', 'iterate', 'join', 'json_table', 'key', 'keys', 'kill', 'lag', 'last_value', 'lateral',
        'lead', 'leading', 'leave', 'left', 'like', 'limit', 'linear', 'lines', 'load', 'localtime', 'localtimestamp', 'lock', 'long',
        'longblob', 'longtext', 'loop', 'low_priority', 'master_bind', 'master_heartbeat_period', 'master_ssl_verify_server_cert', 'match',
        'maxvalue', 'mediumblob', 'mediumint', 'mediumtext', 'middleint', 'minute_microsecond', 'minute_second', 'mod', 'modifies',
        'natural', 'not', 'no_write_to_binlog', 'nth_value', 'ntile', 'null', 'numeric', 'of', 'offset', 'on', 'optimize', 'optimizer_costs',
        'option', 'optionally', 'or', 'order', 'out', 'outer', 'outfile', 'over', 'page_checksum', 'parse_vcol_expr', 'partition',
        'percent_rank', 'position', 'precision', 'primary', 'procedure', 'purge', 'range', 'rank', 'read', 'reads', 'read_write', 'real',
        'recursive', 'ref_system_id', 'references', 'regexp', 'release', 'rename', 'repeat', 'replace', 'require', 'resignal', 'restrict',
        'return', 'returning', 'revoke', 'right', 'rlike', 'row', 'row_number', 'rows', 'schema', 'schemas', 'second_microsecond', 'select',
        'sensitive', 'separator', 'set', 'show', 'signal', 'slow', 'smallint', 'spatial', 'specific', 'sql', 'sql_big_result',
        'sql_calc_found_rows', 'sql_small_result', 'sqlexception', 'sqlstate', 'sqlwarning', 'ssl', 'starting', 'stats_auto_recalc',
        'stats_persistent', 'stats_sample_pages', 'stored', 'straight_join', 'system', 'table', 'terminated', 'then', 'tinyblob', 'tinyint',
        'tinytext', 'to', 'trailing', 'trigger', 'true', 'undo', 'union', 'unique', 'unlock', 'unsigned', 'update', 'usage', 'use', 'using',
        'utc_date', 'utc_time', 'utc_timestamp', 'values', 'varbinary', 'varchar', 'varcharacter', 'varying', 'virtual', 'when', 'where',
        'while', 'window', 'with', 'write', 'xor', 'year_month', 'zerofill',
    ];

    public function test_every_table_takes_the_rows_section_k_shapes(): void
    {
        $this->writeTheLarkspurLedger();
        $counts = $this->writeInvoicingRows();

        $this->assertSame(self::TABLES, array_keys($counts));

        foreach ($counts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table);
        }

        // The three new contact columns: one customer exempt, every other contact on the columns' defaults.
        $this->assertSame(1, DB::table('contacts')->where('tax_exempt', true)->whereNotNull('tax_exempt_note')->where('terms_days', 15)->count());
        $this->assertSame(DB::table('contacts')->count() - 1, DB::table('contacts')->where('tax_exempt', false)->whereNull('tax_exempt_note')->whereNull('terms_days')->count());
    }

    public function test_no_new_column_name_is_a_reserved_word(): void
    {
        $columns = [];

        foreach ([...self::TABLES, 'contacts'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $columns[] = "{$table}.{$column}";
                $this->assertNotContains(strtolower($column), self::RESERVED, "{$table}.{$column} is a reserved word on MySQL or MariaDB");
                $this->assertNotContains(strtolower($table), self::RESERVED, "{$table} is a reserved word on MySQL or MariaDB");
            }
        }

        $this->assertGreaterThan(150, count($columns));
    }

    public function test_quantities_come_back_as_the_same_digits_on_every_engine(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();
        $draft = (int) DB::table('invoice_drafts')->whereNull('issued_invoice_id')->value('id');

        $quantities = ['0.0001', '2.2500', '195.0075', '9999999999.9999', '1234567890.1234', '0.1000', '3.0000'];

        foreach ($quantities as $index => $quantity) {
            InvoiceDraftLine::query()->create(['draft_id' => $draft, 'line_no' => 10 + $index, 'item_id' => null, 'description' => null, 'quantity' => $quantity, 'unit_price_minor' => null, 'account_id' => null, 'taxable' => false]);
        }

        $read = InvoiceDraftLine::query()->where('draft_id', $draft)->where('line_no', '>=', 10)->orderBy('line_no')->get()->map(static fn (InvoiceDraftLine $line): ?string => $line->quantity)->all();
        $this->assertSame($quantities, $read);

        // Through the query builder too, whatever form the engine hands it back in.
        $raw = DB::table('invoice_draft_lines')->where('draft_id', $draft)->where('line_no', '>=', 10)->orderBy('line_no')->pluck('quantity')->all();
        $this->assertSame($quantities, array_map(static fn (mixed $value): ?string => Quantity::read($value), $raw));

        $this->assertSame(['2.0000', '2.2500'], InvoiceLine::query()->orderBy('line_no')->get()->map(static fn (InvoiceLine $line): string => $line->quantity)->all());
    }

    public function test_a_quantity_is_digits_with_at_most_four_places(): void
    {
        $this->assertSame('2.2500', Quantity::normalise('2.25'));
        $this->assertSame('3.0000', Quantity::normalise(' 3 '));
        $this->assertSame('2.2500', Quantity::normalise('2.250000'));
        $this->assertSame('-1.5000', Quantity::normalise('-1.5'));
        $this->assertSame('195.0075', Quantity::read(195.0075));
        $this->assertSame('9999999999.9999', Quantity::read(9999999999.9999));
        $this->assertNull(Quantity::read(null));

        foreach (['', 'abc', '1e3', '2.25001', '12345678901', '1,5', '.5', '0x10'] as $bad) {
            try {
                Quantity::normalise($bad);
                $this->fail("\"{$bad}\" should not be a quantity");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_sums_are_read_exactly(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();

        // SQLite returns a SUM as an integer, MySQL and MariaDB as a decimal string: both go through Money.
        $applied = DB::table('applications')->where('invoice_id', DB::table('invoices')->where('number', 'INV-1045')->value('id'))->sum('amount_minor');
        $this->assertSame(3586, Money::ofMinor($applied)->minor());
        $this->assertSame(36735, Money::ofMinor(DB::table('invoice_lines')->sum('amount_minor'))->minor());
    }

    public function test_the_keys_refuse_what_the_plan_says_the_database_refuses(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();
        $invoice = (array) DB::table('invoices')->where('number', 'INV-1045')->first();
        $carried = (array) DB::table('invoices')->where('kind', 'carried_in')->first();
        $copy = static fn (array $row, array $changes): array => array_merge(array_diff_key($row, ['id' => true]), $changes);

        // A number once per kind; a carried-in "1041" and an issued "1041" may both exist.
        $this->assertRefused(fn () => DB::table('invoices')->insert($copy($invoice, ['entry_id' => null])));
        $this->assertRefused(fn () => DB::table('invoices')->insert($copy($carried, [])));
        DB::table('invoices')->insert($copy($carried, ['kind' => 'invoice', 'entry_id' => null]));

        // An entry is one document's.
        $this->assertRefused(fn () => DB::table('invoices')->insert($copy($invoice, ['number' => 'INV-1046'])));
        $this->assertRefused(fn () => DB::table('invoices')->insert($copy($invoice, ['number' => 'INV-1047', 'entry_id' => 999999])), 'an entry that does not exist');

        // A line number once per invoice.
        $line = (array) DB::table('invoice_lines')->where('line_no', 1)->first();
        $this->assertRefused(fn () => DB::table('invoice_lines')->insert($copy($line, [])));

        // A request key once per kind of document.
        $note = (array) DB::table('credit_notes')->first();
        $this->assertRefused(fn () => DB::table('credit_notes')->insert($copy($note, ['number' => 'CN-0002', 'entry_id' => null])));
        $payment = (array) DB::table('customer_payments')->first();
        $this->assertRefused(fn () => DB::table('customer_payments')->insert($copy($payment, ['entry_id' => $this->bareEntry('J-9201')])));
        $this->assertRefused(fn () => DB::table('customer_payments')->insert($copy($payment, ['request_key' => str_repeat('9', 32)])), 'the same entry');

        // One void per document, and one per reversal entry.
        $void = (array) DB::table('voids')->first();
        $this->assertRefused(fn () => DB::table('voids')->insert($copy($void, ['reversal_entry_id' => $this->bareEntry('J-9202'), 'request_key' => str_repeat('8', 32)])));
        $this->assertRefused(fn () => DB::table('voids')->insert($copy($void, ['document_id' => 999, 'request_key' => str_repeat('7', 32)])));

        // One rate from a date.
        $rate = (array) DB::table('sales_tax_rates')->first();
        $this->assertRefused(fn () => DB::table('sales_tax_rates')->insert($copy($rate, ['rate_millionths' => 82500])));

        // A draft becomes one invoice, and an invoice comes from one draft.
        $this->assertRefused(fn () => DB::table('invoice_drafts')->where('issued_invoice_id', null)->update(['issued_invoice_id' => $invoice['id']]));

        // An application is released once.
        $release = (array) DB::table('applications')->whereNotNull('releases_application_id')->first();
        $this->assertRefused(fn () => DB::table('applications')->insert($copy($release, [])));

        // An "Apply credit" form's key once; a refund draws from each credit once.
        $form = (array) DB::table('credit_applications')->first();
        $this->assertRefused(fn () => DB::table('credit_applications')->insert($copy($form, ['applied_date' => '2027-02-12'])));
        $draw = (array) DB::table('refund_draws')->first();
        $this->assertRefused(fn () => DB::table('refund_draws')->insert($copy($draw, ['amount_minor' => 1])));
        $this->assertRefused(fn () => DB::table('refund_draws')->insert($copy($draw, ['refund_id' => 999999])), 'a refund that does not exist');

        // Many rows may leave each of these empty.
        DB::table('invoice_drafts')->insert(['contact_id' => null, 'issue_date' => null, 'due_date' => null, 'terms_days' => null, 'note' => null, 'memo' => null, 'copied_from_invoice_id' => null, 'version' => 1, 'issued_invoice_id' => null, 'form_key' => null, 'created_by' => null, 'created_at' => '2027-02-15 12:00:00', 'updated_at' => '2027-02-15 12:00:00']);
        $this->assertSame(2, DB::table('invoice_drafts')->whereNull('form_key')->whereNull('issued_invoice_id')->count());
        $this->assertSame(3, DB::table('applications')->whereNull('releases_application_id')->count());
    }

    public function test_nothing_a_row_names_can_be_deleted_and_a_discarded_draft_takes_its_lines(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();

        $item = DB::table('items')->value('id');
        $customer = DB::table('invoices')->value('contact_id');
        $income = DB::table('items')->value('account_id');

        $this->assertRefused(fn () => DB::table('items')->where('id', $item)->delete(), 'a draft line names it');
        $this->assertRefused(fn () => DB::table('contacts')->where('id', $customer)->delete(), 'an invoice names it');
        $this->assertRefused(fn () => DB::table('ledger_accounts')->where('id', $income)->delete(), 'an item and lines name it');
        $this->assertRefused(fn () => DB::table('ledger_entries')->where('number', 'J-9101')->delete(), 'an invoice names it');

        // An issued draft names its invoice; an open one goes with its lines.
        $open = DB::table('invoice_drafts')->whereNull('issued_invoice_id')->value('id');
        DB::table('invoice_drafts')->where('id', $open)->delete();
        $this->assertSame(0, DB::table('invoice_draft_lines')->where('draft_id', $open)->count());
    }

    public function test_the_invoicing_tables_travel_in_foreign_key_order(): void
    {
        $order = TableCatalog::read(DB::connection())->names();
        $before = static fn (string $first, string $then): bool => array_search($first, $order, true) < array_search($then, $order, true);

        foreach (self::TABLES as $table) {
            $this->assertContains($table, $order, "{$table} travels in exports and backups");
        }

        $this->assertTrue($before('ledger_accounts', 'items'));
        $this->assertTrue($before('items', 'invoice_draft_lines'));
        $this->assertTrue($before('invoices', 'invoice_drafts'));
        $this->assertTrue($before('invoices', 'invoice_lines'));
        $this->assertTrue($before('ledger_entries', 'invoices'));
        $this->assertTrue($before('invoices', 'credit_notes'));
        $this->assertTrue($before('credit_notes', 'credit_note_lines'));
        $this->assertTrue($before('invoices', 'applications'));
        $this->assertTrue($before('ledger_entries', 'voids'));
        $this->assertTrue($before('contacts', 'credit_applications'));
        $this->assertTrue($before('customer_refunds', 'refund_draws'));
    }

    private function bareEntry(string $number): int
    {
        return DB::table('ledger_entries')->insertGetId([
            'number' => $number, 'entry_date' => '2027-02-15', 'kind' => 'journal', 'source_type' => 'test', 'source_id' => (int) substr($number, 2),
            'source_event' => 'posted', 'memo' => 'A test entry', 'reverses_entry_id' => null, 'posted_at' => '2027-02-15 12:00:00', 'posted_by' => null,
            'fingerprint' => str_repeat('e', 64),
        ]);
    }

    private function assertRefused(callable $write, string $why = ''): void
    {
        try {
            $write();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The database should have refused this row. '.$why);
    }
}
