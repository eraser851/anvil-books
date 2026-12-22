<?php

namespace Tests\Feature\Expenses;

use Anvil\Core\Money;
use Anvil\Platform\Transfer\TableCatalog;
use App\Ledger\Gates;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\Receipt;
use App\Models\ReceiptRemoval;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Feature\Invoicing\InvoicingTablesTest;
use Tests\Support\WritesExpenseRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The tables of expenses (the expenses plan's section N) on whichever engine
 * ANVIL_TEST_DB selects: they have the plan's columns and take rows as the
 * plan shapes them, their keys refuse what the plan says the database refuses
 * (an entry or a request key named twice, a line number twice, a second
 * removal of a receipt, a delete of anything a row names), lines add up
 * exactly through brick/math, the models read the rows back, no column name
 * is a word MySQL or MariaDB reserves, and the migrations go onto books that
 * already hold rows. The record-expenses gate is here too.
 */
class ExpensesTablesTest extends TestCase
{
    use RunsOnEngines;
    use WritesExpenseRows;
    use WritesTheLarkspurLedger;

    /** Section N's tables and their columns, in its order. */
    private const COLUMNS = [
        'expenses' => [
            'id', 'kind', 'contact_id', 'expense_date', 'account_id', 'amount_minor', 'method', 'reference', 'memo', 'refunds_expense_id',
            'tax_from', 'tax_to', 'copied_from_expense_id', 'entry_id', 'request_key', 'recorded_at', 'recorded_by',
        ],
        'expense_lines' => ['id', 'expense_id', 'line_no', 'account_id', 'amount_minor', 'memo'],
        'transfers' => ['id', 'transfer_date', 'from_account_id', 'to_account_id', 'amount_minor', 'reference', 'memo', 'entry_id', 'request_key', 'recorded_at', 'recorded_by'],
        'receipts' => ['id', 'document_type', 'document_id', 'sha256', 'name', 'media_type', 'size_bytes', 'request_key', 'attached_at', 'attached_by'],
        'receipt_removals' => ['id', 'receipt_id', 'reason', 'request_key', 'removed_at', 'removed_by'],
    ];

    /** The columns that may be empty; every other one must be given. */
    private const NULLABLE = [
        'expenses' => ['contact_id', 'method', 'reference', 'memo', 'refunds_expense_id', 'tax_from', 'tax_to', 'copied_from_expense_id', 'recorded_by'],
        'expense_lines' => ['memo'],
        'transfers' => ['reference', 'memo', 'recorded_by'],
        'receipts' => ['attached_by'],
        'receipt_removals' => ['reason', 'removed_by'],
    ];

    /** The indexes the plan names, by the columns they cover, and whether each is unique. */
    private const INDEXES = [
        'expenses' => [
            [['entry_id'], true], [['request_key'], true], [['contact_id', 'expense_date'], false], [['account_id', 'expense_date'], false], [['expense_date'], false],
        ],
        'expense_lines' => [[['expense_id', 'line_no'], true]],
        'transfers' => [[['entry_id'], true], [['request_key'], true], [['transfer_date'], false]],
        'receipts' => [[['request_key'], true], [['document_type', 'document_id'], false], [['sha256'], false]],
        'receipt_removals' => [[['receipt_id'], true], [['request_key'], true]],
    ];

    /** The migrations, in the order they run. */
    private const MIGRATIONS = [
        '2026_12_21_100000_add_default_account_id_to_contacts_table',
        '2026_12_21_100100_create_expenses_tables',
        '2026_12_21_100200_create_transfers_table',
        '2026_12_21_100300_create_receipts_tables',
    ];

    public function test_the_tables_have_section_ns_columns_and_indexes(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $this->assertSame($columns, Schema::getColumnListing($table), $table);

            $nullable = array_column(array_filter(Schema::getColumns($table), static fn (array $column): bool => $column['nullable']), 'name');
            $this->assertSame(self::NULLABLE[$table], $nullable, "{$table}: the columns that may be empty");

            foreach (self::INDEXES[$table] as [$covers, $unique]) {
                $this->assertTrue(Schema::hasIndex($table, $covers, $unique ? 'unique' : null), "{$table}: an index on ".implode(', ', $covers));
            }
        }

        $this->assertTrue(Schema::hasColumn('contacts', 'default_account_id'));
    }

    public function test_every_table_takes_the_rows_section_n_shapes(): void
    {
        $this->writeTheLarkspurLedger();
        $counts = $this->writeExpenseRows();

        $this->assertSame(array_keys(self::COLUMNS), array_keys($counts));

        foreach ($counts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table);
        }

        // Invoicing's voids table takes an expense's void as it is.
        $this->assertSame(1, DB::table('voids')->where('document_type', 'expense')->count());

        // One vendor has a default account; every other contact has none.
        $this->assertSame(1, DB::table('contacts')->whereNotNull('default_account_id')->count());
    }

    public function test_no_new_column_name_is_a_reserved_word(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $this->assertNotContains($table, InvoicingTablesTest::RESERVED, "{$table} is a reserved word on MySQL or MariaDB");

            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertNotContains(strtolower($column), InvoicingTablesTest::RESERVED, "{$table}.{$column} is a reserved word on MySQL or MariaDB");
            }
        }

        $this->assertNotContains('default_account_id', InvoicingTablesTest::RESERVED);
    }

    public function test_the_lines_of_each_row_add_up_to_its_amount_read_exactly(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeExpenseRows();

        // SQLite returns a SUM as an integer, MySQL and MariaDB as a decimal string: both go through Money.
        foreach (DB::table('expenses')->get() as $expense) {
            $lines = DB::table('expense_lines')->where('expense_id', $expense->id)->sum('amount_minor');
            $this->assertSame((int) $expense->amount_minor, Money::ofMinor($lines)->minor(), "expense {$expense->id}");
        }

        // The largest amount the plan allows, a cent under a million million, is kept whole.
        $line = $this->copyOf('expense_lines', ['line_no' => 9, 'amount_minor' => 99999999999999]);
        DB::table('expense_lines')->insert($line);
        $this->assertSame(99999999999999, ExpenseLine::query()->where('line_no', 9)->firstOrFail()->amount_minor);
    }

    public function test_the_keys_refuse_what_the_plan_says_the_database_refuses(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeExpenseRows();

        // An entry is one document's, and a request key makes one document; both must be there.
        foreach (['expenses' => 'J-960', 'transfers' => 'J-961'] as $table => $number) {
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, ['request_key' => str_repeat('9', 32)])), "{$table}: the same entry");
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, ['entry_id' => $this->bareEntry($number.'1')])), "{$table}: the same request key");
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, ['entry_id' => 999999, 'request_key' => str_repeat('9', 32)])), "{$table}: an entry that does not exist");
            $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, ['entry_id' => null, 'request_key' => str_repeat('9', 32)])), "{$table}: no entry");
            DB::table($table)->insert($this->copyOf($table, ['entry_id' => $this->bareEntry($number.'2'), 'request_key' => str_repeat('9', 32)]));
        }

        // Every row an expense names must exist.
        foreach (['contact_id', 'account_id', 'refunds_expense_id', 'copied_from_expense_id'] as $index => $column) {
            $row = $this->copyOf('expenses', ['entry_id' => $this->bareEntry('J-962'.$index), 'request_key' => str_repeat('8', 31).$index]);
            $this->assertRefused(fn () => DB::table('expenses')->insert([$column => 999999] + $row), "{$column} that does not exist");
        }

        foreach (['from_account_id', 'to_account_id'] as $index => $column) {
            $row = $this->copyOf('transfers', ['entry_id' => $this->bareEntry('J-963'.$index), 'request_key' => str_repeat('7', 31).$index]);
            $this->assertRefused(fn () => DB::table('transfers')->insert([$column => 999999] + $row), "{$column} that does not exist");
        }

        // A line number once per expense, on an expense and an account that exist.
        $this->assertRefused(fn () => DB::table('expense_lines')->insert($this->copyOf('expense_lines', [])));
        $this->assertRefused(fn () => DB::table('expense_lines')->insert($this->copyOf('expense_lines', ['expense_id' => 999999])));
        $this->assertRefused(fn () => DB::table('expense_lines')->insert($this->copyOf('expense_lines', ['line_no' => 9, 'account_id' => 999999])));

        // A receipt form's key once; the same file again with another key is a row the service decides about.
        $this->assertRefused(fn () => DB::table('receipts')->insert($this->copyOf('receipts', [])));
        DB::table('receipts')->insert($this->copyOf('receipts', ['request_key' => str_repeat('6', 32)]));

        // One removal per receipt, and one per form.
        $kept = (int) DB::table('receipts')->where('document_type', 'transfer')->value('id');
        $this->assertRefused(fn () => DB::table('receipt_removals')->insert($this->copyOf('receipt_removals', ['request_key' => str_repeat('5', 32)])), 'a second removal');
        $this->assertRefused(fn () => DB::table('receipt_removals')->insert($this->copyOf('receipt_removals', ['receipt_id' => $kept])), 'the same request key');
        $this->assertRefused(fn () => DB::table('receipt_removals')->insert($this->copyOf('receipt_removals', ['receipt_id' => 999999, 'request_key' => str_repeat('5', 32)])), 'a receipt that does not exist');

        // An expense is voided once, by invoicing's own key; a transfer with the same id is another document.
        $void = ['reversal_entry_id' => $this->bareEntry('J-9641'), 'request_key' => str_repeat('4', 32)];
        $this->assertRefused(fn () => DB::table('voids')->insert($this->copyOf('voids', $void)));
        DB::table('voids')->insert($this->copyOf('voids', ['document_type' => 'transfer'] + $void));

        // A vendor's default account is an account in the chart.
        $this->assertRefused(fn () => DB::table('contacts')->where('is_vendor', true)->update(['default_account_id' => 999999]));
    }

    public function test_nothing_a_row_names_can_be_deleted(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeExpenseRows();

        // A new vendor and new accounts, which only the rows below name.
        $at = '2027-05-20 12:00:00';
        $account = static fn (string $code): int => DB::table('ledger_accounts')->insertGetId([
            'code' => $code, 'name' => "Test {$code}", 'type' => 'expense', 'subtype' => 'expense', 'contra' => false, 'role' => null, 'description' => null,
            'retired_at' => null, 'created_at' => $at, 'updated_at' => $at,
        ]);
        [$default, $paidFrom, $onLine, $from, $to, $unused] = array_map($account, ['6901', '6902', '6903', '6904', '6905', '6906']);
        $vendor = DB::table('contacts')->insertGetId(['name' => 'Test vendor', 'is_customer' => false, 'is_vendor' => true, 'default_account_id' => $default, 'created_at' => $at, 'updated_at' => $at]);
        $paid = $this->bareEntry('J-9701');
        $moved = $this->bareEntry('J-9702');
        $expense = DB::table('expenses')->insertGetId($this->copyOf('expenses', ['contact_id' => $vendor, 'account_id' => $paidFrom, 'entry_id' => $paid, 'request_key' => str_repeat('9', 32)]));
        DB::table('expense_lines')->insert(['expense_id' => $expense, 'line_no' => 1, 'account_id' => $onLine, 'amount_minor' => 100, 'memo' => null]);
        DB::table('transfers')->insert($this->copyOf('transfers', ['from_account_id' => $from, 'to_account_id' => $to, 'entry_id' => $moved, 'request_key' => str_repeat('9', 32)]));

        foreach (['a default account' => $default, 'the account paid from' => $paidFrom, 'a line\'s account' => $onLine, 'a transfer\'s from' => $from, 'a transfer\'s to' => $to] as $why => $id) {
            $this->assertRefused(fn () => DB::table('ledger_accounts')->where('id', $id)->delete(), $why);
        }

        $this->assertRefused(fn () => DB::table('contacts')->where('id', $vendor)->delete(), 'an expense names the vendor');
        $this->assertRefused(fn () => DB::table('ledger_entries')->where('id', $paid)->delete(), 'an expense names the entry');
        $this->assertRefused(fn () => DB::table('ledger_entries')->where('id', $moved)->delete(), 'a transfer names the entry');
        $this->assertRefused(fn () => DB::table('expenses')->where('id', $expense)->delete(), 'a line names the expense');

        $refunded = DB::table('expenses')->whereNotNull('refunds_expense_id')->value('refunds_expense_id');
        $original = DB::table('expenses')->whereNotNull('copied_from_expense_id')->value('copied_from_expense_id');
        DB::table('expense_lines')->whereIn('expense_id', [$refunded, $original])->delete();
        $this->assertRefused(fn () => DB::table('expenses')->where('id', $refunded)->delete(), 'a refund names the expense');
        $this->assertRefused(fn () => DB::table('expenses')->where('id', $original)->delete(), 'a copy names the expense');
        $this->assertRefused(fn () => DB::table('receipts')->where('id', DB::table('receipt_removals')->value('receipt_id'))->delete(), 'a removal names the receipt');

        // What nothing names can go, so the refusals above are the rows' own.
        $this->assertSame(1, DB::table('ledger_accounts')->where('id', $unused)->delete());
    }

    public function test_the_models_read_the_rows_and_what_they_name(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeExpenseRows();

        $refund = Expense::query()->where('kind', Expense::KIND_VENDOR_REFUND)->firstOrFail();
        $charge = $refund->refundedExpense;
        $this->assertInstanceOf(Expense::class, $charge);
        $this->assertSame(['418.60', '2027-05-10', Expense::KIND_EXPENSE], [$charge->amount()->toPlainString(), $charge->expense_date, $charge->kind]);
        $this->assertSame([$refund->id], $charge->refunds->modelKeys());
        $this->assertSame(['349.00', '84.60', '-15.00'], $charge->lines->map(static fn (ExpenseLine $line): string => $line->amount()->toPlainString())->all());
        $this->assertSame(['1500', '5010', '5010'], $charge->lines->map(static fn (ExpenseLine $line): string => $line->account->code)->all());
        $this->assertSame($charge->id, $charge->lines->firstOrFail()->expense->id);
        $this->assertSame(['2010', 'J-9501'], [$charge->account->code, $charge->entry->number]);
        $this->assertSame('5010', $charge->contact->defaultAccount->code);
        $this->assertSame('2027-05-20 12:00:00', $charge->recorded_at->format('Y-m-d H:i:s'));

        $tax = Expense::query()->where('kind', Expense::KIND_SALES_TAX_PAYMENT)->firstOrFail();
        $this->assertSame(['2027-01-01', '2027-03-31'], [$tax->tax_from, $tax->tax_to]);

        $copy = Expense::query()->whereNotNull('copied_from_expense_id')->firstOrFail();
        $this->assertSame('2000.00', $copy->copiedFrom->amount()->toPlainString());
        $this->assertNull($copy->contact);

        $transfer = Transfer::query()->firstOrFail();
        $this->assertSame(['1010', '2010', '239.29', 'J-9507'], [$transfer->fromAccount->code, $transfer->toAccount->code, $transfer->amount()->toPlainString(), $transfer->entry->number]);

        $removal = ReceiptRemoval::query()->firstOrFail();
        $this->assertSame('another shop.pdf', $removal->receipt->name);
        $this->assertSame($removal->id, $removal->receipt->removal->id);
        $this->assertSame(2, Receipt::query()->whereDoesntHave('removal')->count());

        // A row is added through its model.
        $line = $copy->lines()->create(['line_no' => 2, 'account_id' => $copy->account_id, 'amount_minor' => 5, 'memo' => null]);
        $this->assertSame(5, ExpenseLine::query()->findOrFail($line->id)->amount_minor);

        $this->assertNull(Contact::query()->where('is_customer', true)->firstOrFail()->defaultAccount);
    }

    public function test_the_tables_travel_in_foreign_key_order(): void
    {
        $order = TableCatalog::read(DB::connection())->names();
        $before = static fn (string $first, string $then): bool => array_search($first, $order, true) < array_search($then, $order, true);

        foreach (array_keys(self::COLUMNS) as $table) {
            $this->assertContains($table, $order, "{$table} travels in exports and backups");
        }

        // contacts names an account now, so the chart goes first.
        $this->assertTrue($before('ledger_accounts', 'contacts'));
        $this->assertTrue($before('contacts', 'expenses'));
        $this->assertTrue($before('ledger_entries', 'expenses'));
        $this->assertTrue($before('expenses', 'expense_lines'));
        $this->assertTrue($before('ledger_entries', 'transfers'));
        $this->assertTrue($before('receipts', 'receipt_removals'));
    }

    public function test_the_migrations_go_onto_books_that_hold_rows_and_come_off_again(): void
    {
        $migrations = array_map(static fn (string $name): object => require database_path("migrations/{$name}.php"), self::MIGRATIONS);

        // Back to the layout before expenses, then a year of books in it.
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        foreach (array_keys(self::COLUMNS) as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        $this->assertFalse(Schema::hasColumn('contacts', 'default_account_id'));
        $this->writeTheLarkspurLedger();
        $contacts = $this->rowsOf('contacts');
        $lines = $this->rowsOf('ledger_lines');

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertSame(array_map(static fn (array $row): array => $row + ['default_account_id' => null], $contacts), $this->rowsOf('contacts'));
        $this->assertSame($lines, $this->rowsOf('ledger_lines'));

        // The keys that name a contact still hold after its table changed.
        $named = DB::table('ledger_lines')->whereNotNull('contact_id')->value('contact_id');
        $this->assertRefused(fn () => DB::table('contacts')->where('id', $named)->delete(), 'a ledger line names it');

        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);
        $this->writeExpenseRows();
    }

    public function test_record_expenses_is_the_owners_alone(): void
    {
        foreach ([1 => 'owner', 2 => 'second'] as $id => $name) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => "{$name}@example.test", 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);
        }

        $this->assertArrayHasKey('record-expenses', Gates::GATES);
        $this->assertTrue(Gate::forUser(User::query()->findOrFail(1))->allows('record-expenses'));
        $this->assertFalse(Gate::forUser(User::query()->findOrFail(2))->allows('record-expenses'));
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

    /** @return list<array<string, mixed>> */
    private function rowsOf(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    private function bareEntry(string $number): int
    {
        return DB::table('ledger_entries')->insertGetId([
            'number' => $number, 'entry_date' => '2027-05-20', 'kind' => 'journal', 'source_type' => 'test', 'source_id' => (int) substr($number, 2),
            'source_event' => 'posted', 'memo' => 'A test entry', 'reverses_entry_id' => null, 'posted_at' => '2027-05-20 12:00:00', 'posted_by' => null,
            'fingerprint' => str_repeat('e', 64),
        ]);
    }

    private function assertRefused(callable $write, string $why = ''): void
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
