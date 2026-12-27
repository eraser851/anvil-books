<?php

namespace Tests\Feature\Bills;

use Anvil\Platform\Transfer\TableCatalog;
use App\Ledger\InsertOnlyTables;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\PayablesSetting;
use App\Models\Receipt;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Models\VendorCredit;
use App\Models\VendorCreditDraw;
use App\Models\VendorCreditLine;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Feature\Invoicing\InvoicingTablesTest;
use Tests\Support\WritesBillRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The tables of bills (the bills plan's section I) on whichever engine
 * ANVIL_TEST_DB selects: they have the plan's columns and take rows as the
 * plan shapes them, their keys refuse what the plan says the database refuses
 * (a request key or an entry named twice, an application released twice, a
 * delete of anything a row names), the models read the rows back, no name is a
 * word MySQL or MariaDB reserves, and the migrations go onto books that
 * already hold rows. What the services write is tested with each service.
 */
class BillsTablesTest extends TestCase
{
    use RunsOnEngines;
    use WritesBillRows;
    use WritesTheLarkspurLedger;

    /** Section I's tables and their columns; "?" marks one that may be empty. */
    private const COLUMNS = [
        'vendor_bills' => ['id', 'kind', 'contact_id', 'number?', 'bill_date', 'due_date', 'total_minor', 'memo?', 'copied_from_vendor_bill_id?', 'entry_id?', 'request_key', 'recorded_at', 'recorded_by?'],
        'vendor_bill_lines' => ['id', 'vendor_bill_id', 'line_no', 'account_id', 'amount_minor', 'memo?'],
        'vendor_credits' => ['id', 'kind', 'contact_id', 'number?', 'credit_date', 'vendor_bill_id?', 'total_minor', 'memo?', 'copied_from_vendor_credit_id?', 'entry_id?', 'request_key', 'recorded_at', 'recorded_by?'],
        'vendor_credit_lines' => ['id', 'vendor_credit_id', 'line_no', 'account_id', 'amount_minor', 'memo?'],
        'bill_payments' => ['id', 'contact_id', 'payment_date', 'account_id', 'amount_minor', 'method', 'reference?', 'memo?', 'copied_from_bill_payment_id?', 'entry_id', 'request_key', 'recorded_at', 'recorded_by?'],
        'bill_applications' => ['id', 'vendor_bill_id', 'from_type', 'from_id', 'amount_minor', 'applied_date', 'reason?', 'releases_application_id?', 'request_key', 'line_no', 'recorded_at', 'recorded_by?'],
        'vendor_credit_refunds' => ['id', 'contact_id', 'refund_date', 'account_id', 'amount_minor', 'method', 'reference?', 'memo?', 'entry_id', 'request_key', 'recorded_at', 'recorded_by?'],
        'vendor_credit_draws' => ['id', 'refund_id', 'from_type', 'from_id', 'amount_minor'],
        'payables_settings' => ['id', 'start_date?', 'created_at?', 'updated_at?'],
    ];

    /** The indexes, by the columns they cover, and whether each is unique. */
    private const INDEXES = [
        'vendor_bills' => [[['request_key'], true], [['entry_id'], true], [['contact_id', 'due_date'], false], [['contact_id', 'number'], false]],
        'vendor_bill_lines' => [[['vendor_bill_id', 'line_no'], true]],
        'vendor_credits' => [[['request_key'], true], [['entry_id'], true], [['contact_id', 'credit_date'], false], [['contact_id', 'number'], false]],
        'vendor_credit_lines' => [[['vendor_credit_id', 'line_no'], true]],
        'bill_payments' => [[['request_key'], true], [['entry_id'], true], [['account_id', 'payment_date'], false]],
        'bill_applications' => [[['request_key', 'line_no'], true], [['releases_application_id'], true], [['vendor_bill_id', 'applied_date'], false], [['from_type', 'from_id'], false]],
        'vendor_credit_refunds' => [[['request_key'], true], [['entry_id'], true]],
        'vendor_credit_draws' => [[['refund_id', 'from_type', 'from_id'], true], [['from_type', 'from_id'], false]],
        'payables_settings' => [],
    ];

    /** The migrations, in the order they run. */
    private const MIGRATIONS = [
        '2026_12_26_100000_add_vendor_terms_days_to_contacts_table',
        '2026_12_26_100100_create_payables_settings_table',
        '2026_12_26_100200_create_vendor_bills_tables',
        '2026_12_26_100300_create_vendor_credits_tables',
        '2026_12_26_100400_create_bill_payments_table',
        '2026_12_26_100500_create_bill_applications_table',
        '2026_12_26_100600_create_vendor_credit_refunds_tables',
    ];

    private function books(): array
    {
        $this->writeTheLarkspurLedger();

        return $this->writeBillRows();
    }

    public function test_the_tables_have_section_is_columns_and_indexes(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $found = array_map(static fn (array $column): string => $column['name'].($column['nullable'] ? '?' : ''), Schema::getColumns($table));
            $this->assertSame($columns, $found, $table);

            foreach (self::INDEXES[$table] as [$covers, $unique]) {
                $this->assertTrue(Schema::hasIndex($table, $covers, $unique ? 'unique' : null), "{$table}: an index on ".implode(', ', $covers));
            }
        }

        $this->assertTrue(collect(Schema::getColumns('contacts'))->firstWhere('name', 'vendor_terms_days')['nullable'] ?? false);
    }

    public function test_every_table_takes_the_rows_section_i_shapes_and_all_but_the_setting_are_insert_only(): void
    {
        $counts = $this->books();
        $this->assertSame(array_keys(self::COLUMNS), array_keys($counts));

        foreach ($counts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table);
            $this->assertSame($table !== 'payables_settings', array_key_exists($table, InsertOnlyTables::TABLES), $table);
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

        // One form, one document; and one entry, one document. A carried-in one has no entry, however many there are.
        foreach (['vendor_bills', 'vendor_credits', 'bill_payments', 'vendor_credit_refunds'] as $table) {
            $posted = array_diff_key((array) DB::table($table)->whereNotNull('entry_id')->orderBy('id')->first(), ['id' => true]);
            $this->assertRefused(fn () => DB::table($table)->insert($other + $posted), "{$table}: the same entry");
        }

        foreach (['vendor_bills', 'vendor_credits'] as $table) {
            $carriedIn = array_diff_key((array) DB::table($table)->whereNull('entry_id')->first(), ['id' => true]);
            $this->assertRefused(fn () => DB::table($table)->insert($carriedIn), "{$table}: the same request key");
            // The same vendor's number twice is the service's to ask about, not the database's to refuse.
            DB::table($table)->insert($other + $carriedIn);
        }

        foreach (['bill_payments', 'vendor_credit_refunds'] as $table) {
            $free = DB::table('ledger_entries')->where('kind', 'journal')->value('id');
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, ['entry_id' => $free])), "{$table}: the same request key");
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, ['entry_id' => null] + $other)), "{$table}: no entry");
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, ['entry_id' => $free, 'method' => null] + $other)), "{$table}: no method");
        }

        foreach (['vendor_bill_lines', 'vendor_credit_lines'] as $table) {
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, [])), "{$table}: a line number twice");
        }

        // One form writes several applications, but a form sent twice meets its own first row.
        $this->assertSame(1, DB::table('bill_applications')->where('line_no', 2)->count());
        $this->assertRefused(fn () => DB::table('bill_applications')->insert($this->copyOf('bill_applications', [])), 'the same form again');
        DB::table('bill_applications')->insert($this->copyOf('bill_applications', ['line_no' => 3]));
        $this->assertRefused(fn () => DB::table('bill_applications')->insert($this->copyOf('bill_applications', ['request_key' => null])), 'an application with no key');

        // An application is released once.
        $release = array_diff_key((array) DB::table('bill_applications')->whereNotNull('releases_application_id')->first(), ['id' => true]);
        $this->assertRefused(fn () => DB::table('bill_applications')->insert($other + $release), 'a second release');

        // A refund draws from a credit once; from another it may.
        $this->assertRefused(fn () => DB::table('vendor_credit_draws')->insert($this->copyOf('vendor_credit_draws', [])), 'the same credit twice');
        DB::table('vendor_credit_draws')->insert($this->copyOf('vendor_credit_draws', ['from_id' => 4]));

        $this->assertRefused(fn () => DB::table('payables_settings')->insert(['id' => 1, 'start_date' => null]), 'a second row of the setting');
    }

    public function test_everything_a_row_names_must_exist_and_cannot_be_deleted(): void
    {
        $this->books();
        $names = [
            'vendor_bills' => ['contact_id', 'copied_from_vendor_bill_id', 'entry_id'], 'vendor_bill_lines' => ['vendor_bill_id', 'account_id'],
            'vendor_credits' => ['contact_id', 'vendor_bill_id', 'copied_from_vendor_credit_id', 'entry_id'], 'vendor_credit_lines' => ['vendor_credit_id', 'account_id'],
            'bill_payments' => ['contact_id', 'account_id', 'copied_from_bill_payment_id', 'entry_id'], 'bill_applications' => ['vendor_bill_id', 'releases_application_id'],
            'vendor_credit_refunds' => ['contact_id', 'account_id', 'entry_id'], 'vendor_credit_draws' => ['refund_id'],
        ];
        $free = DB::table('ledger_entries')->where('kind', 'journal')->value('id');

        foreach ($names as $table => $columns) {
            $keys = Schema::getForeignKeys($table);
            $this->assertEqualsCanonicalizing($columns, array_merge(...array_column($keys, 'columns')), "{$table}: its foreign keys");

            foreach ($keys as $key) {
                $this->assertContains(strtolower($key['on_delete']), ['restrict', 'no action'], "{$table}: a delete is refused, not carried on");
            }

            // Everything else about the row would go in, as the last insert shows.
            $fresh = array_filter(['request_key' => str_repeat('e', 32), 'line_no' => 9, 'entry_id' => $free, 'from_id' => 9], static fn (string $column): bool => Schema::hasColumn($table, $column), ARRAY_FILTER_USE_KEY);

            foreach ($columns as $column) {
                $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, [$column => 999999] + $fresh)), "{$table}.{$column} that does not exist");
            }

            $this->assertTrue(DB::table($table)->insert($this->copyOf($table, $fresh)), $table);
        }

        // Rows of bills that others name.
        foreach (['vendor_bills', 'vendor_credits', 'bill_payments', 'bill_applications', 'vendor_credit_refunds'] as $table) {
            $this->assertRefused(fn () => DB::table($table)->delete(), "{$table}: something names a row");
        }

        $this->assertRefused(fn () => DB::table('contacts')->where('id', DB::table('vendor_bills')->value('contact_id'))->delete(), 'a vendor with a bill');
    }

    public function test_the_models_read_the_rows_and_what_they_name(): void
    {
        $this->books();

        $carriedIn = VendorBill::query()->findOrFail(1);
        $this->assertSame([true, null, 0, 'Bill 1'], [$carriedIn->isCarriedIn(), $carriedIn->entry, $carriedIn->lines->count(), $carriedIn->label()]);
        $bill = VendorBill::query()->findOrFail(2);
        $this->assertSame([false, '312.40', '2027-05-04', '2027-06-03'], [$bill->isCarriedIn(), $bill->total()->toPlainString(), $bill->bill_date, $bill->due_date]);
        $this->assertSame([['5010', '320.00'], ['5010', '-7.60']], $bill->lines->map(static fn (VendorBillLine $line): array => [$line->account->code, $line->amount()->toPlainString()])->all());
        $this->assertSame([$bill->id, $bill->id], [$bill->lines->first()?->bill->id, $bill->credits->sole()->bill?->id]);
        $this->assertSame(['vendor_bill', 2, 30], [$bill->entry?->source_type, $bill->entry?->source_id, $bill->contact->vendor_terms_days]);
        $this->assertSame([2, 3], $bill->applications->pluck('id')->all());
        $this->assertSame(3, VendorBill::query()->findOrFail(4)->copiedFrom?->id);

        $credit = VendorCredit::query()->findOrFail(1);
        $this->assertSame(['Vendor credit 1', '46.80', '2027-05-07', false], [$credit->label(), $credit->total()->toPlainString(), $credit->credit_date, $credit->isCarriedIn()]);
        $this->assertSame([3], $credit->applications->pluck('id')->all(), 'payment 1 has the same id and is not a credit');
        $this->assertSame(['5010', '46.80', 1], [$credit->lines->sole()->account->code, $credit->lines->sole()->amount()->toPlainString(), $credit->lines->sole()->credit->id]);
        $this->assertInstanceOf(VendorCreditLine::class, $credit->lines->sole());
        $this->assertSame([3, 'vendor_credit', $credit->contact_id], [VendorCredit::query()->findOrFail(4)->copiedFrom?->id, $credit->entry?->kind, $credit->contact->id]);
        $this->assertSame(['30.00'], VendorCredit::query()->findOrFail(2)->draws->map(static fn (VendorCreditDraw $draw): string => $draw->amount()->toPlainString())->all());

        $payment = BillPayment::query()->findOrFail(1);
        $this->assertSame(['Bill payment 1', '300.00', '1010', 'check', '1301'], [$payment->label(), $payment->amount()->toPlainString(), $payment->account->code, $payment->method, $payment->reference]);
        $this->assertSame([[1, 2], ['25.00']], [$payment->applications->pluck('id')->all(), $payment->draws->map(static fn (VendorCreditDraw $draw): string => $draw->amount()->toPlainString())->all()]);
        $this->assertSame([2, 'paid', $payment->contact_id], [BillPayment::query()->findOrFail(3)->copiedFrom?->id, $payment->entry->source_event, $payment->contact->id]);

        $release = BillApplication::query()->whereNotNull('releases_application_id')->sole();
        $this->assertSame(['-100.00', 4, 4, '2027-05-12'], [$release->amount()->toPlainString(), $release->released?->id, $release->bill->id, $release->applied_date]);

        $refund = VendorCreditRefund::query()->findOrFail(1);
        $this->assertSame(['Credit refund 1', '55.00', '1010', 'refunded', $refund->contact_id], [$refund->label(), $refund->amount()->toPlainString(), $refund->account->code, $refund->entry->source_event, $refund->contact->id]);
        $this->assertSame([[BillApplication::FROM_CREDIT, 2, 1], [BillApplication::FROM_PAYMENT, 1, 1]], $refund->draws->map(static fn (VendorCreditDraw $draw): array => [$draw->from_type, $draw->from_id, $draw->refund->id])->all());

        $this->assertSame('2027-05-01', PayablesSetting::query()->sole()->start_date);
        $this->assertNull(Contact::query()->findOrFail(VendorBill::query()->findOrFail(3)->contact_id)->vendor_terms_days);
    }

    public function test_a_void_names_each_of_the_four_and_a_file_is_kept_with_a_bill_or_a_credit(): void
    {
        $this->books();
        $types = [VendorBill::DOCUMENT_TYPE, VendorCredit::DOCUMENT_TYPE, BillPayment::DOCUMENT_TYPE, VendorCreditRefund::DOCUMENT_TYPE];

        $this->assertSame($types, DocumentVoid::query()->orderBy('id')->get()->map(static fn (DocumentVoid $void): string => $void->document_type)->filter(static fn (string $type): bool => in_array($type, $types, true))->values()->all());
        $this->assertSame([], array_diff($types, DocumentVoid::DOCUMENT_TYPES));

        foreach ([VendorBill::DOCUMENT_TYPE, VendorCredit::DOCUMENT_TYPE] as $type) {
            $this->assertContains($type, Receipt::DOCUMENT_TYPES);
            Receipt::query()->create(['document_type' => $type, 'document_id' => 2, 'sha256' => str_repeat('a', 64), 'name' => 'bill.pdf', 'media_type' => 'application/pdf', 'size_bytes' => 38, 'request_key' => md5($type), 'attached_at' => '2027-05-20 12:00:00', 'attached_by' => 1]);
        }

        $this->assertSame(2, Receipt::query()->whereIn('document_type', $types)->count());

        // A document is voided once.
        $this->assertRefused(fn () => DB::table('voids')->insert(['request_key' => str_repeat('f', 32), 'reversal_entry_id' => DB::table('ledger_entries')->where('kind', 'journal')->value('id')] + $this->copyOf('voids', [])), 'a second void');
    }

    public function test_the_tables_travel_in_foreign_key_order(): void
    {
        $order = array_flip(TableCatalog::read(DB::connection())->names());

        foreach (array_keys(self::COLUMNS) as $table) {
            $this->assertArrayHasKey($table, $order, "{$table} travels in exports and backups");

            foreach (Schema::getForeignKeys($table) as $key) {
                if ($key['foreign_table'] !== $table) {
                    $this->assertLessThan($order[$table], $order[$key['foreign_table']], "{$key['foreign_table']} goes before {$table}");
                }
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

        $this->assertFalse(Schema::hasColumn('contacts', 'vendor_terms_days'));
        $this->writeTheLarkspurLedger();
        [$lines, $contacts] = [DB::table('ledger_lines')->orderBy('id')->get()->all(), DB::table('contacts')->orderBy('id')->get()->all()];

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertEquals($lines, DB::table('ledger_lines')->orderBy('id')->get()->all());
        $this->assertEquals($contacts, DB::table('contacts')->orderBy('id')->get()->map(static function (object $row): object {
            unset($row->vendor_terms_days);

            return $row;
        })->all());
        $this->assertSame(0, DB::table('contacts')->whereNotNull('vendor_terms_days')->count(), 'no vendor has terms it was not given');
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);
        $this->writeBillRows();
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
