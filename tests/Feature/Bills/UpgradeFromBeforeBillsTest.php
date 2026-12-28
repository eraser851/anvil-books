<?php

namespace Tests\Feature\Bills;

use Anvil\Core\Money;
use Anvil\Core\SchemaFingerprint;
use App\Banking\AccountsAtTheBank;
use App\Banking\BankImports;
use App\Banking\BankRecordings;
use App\Banking\ImportTicks;
use App\Banking\RecordAs;
use App\Banking\StatementCheck;
use App\Banking\StatementReading;
use App\Banking\UndepositedFunds;
use App\Bills\PayablesSettings;
use App\Contacts\Contacts;
use App\Expenses\CardAccounts;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\MoneyOut;
use App\Expenses\PaidToVendors;
use App\Expenses\ReceiptsCheck;
use App\Expenses\TransferList;
use App\Expenses\VendorReading;
use App\Invoicing\DocumentsCheck;
use App\Invoicing\Receivables;
use App\Invoicing\SalesTaxSummary;
use App\Journal\JournalDrafts;
use App\Ledger\Balances;
use App\Ledger\Reasons;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\GeneralLedger;
use App\Ledger\Reports\IncomeStatement;
use App\Ledger\Reports\Journal;
use App\Ledger\Reports\TrialBalance;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Reconciliation;
use App\Recurring\DueList;
use BackedEnum;
use Closure;
use DateTimeInterface;
use FilesystemIterator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ComparesLarkspurBillsReadings;
use Tests\Support\RecordsBills;
use Tests\Support\StagesLarkspurBank;
use Tests\TestCase;

/**
 * An install from before bills upgrades with its books unchanged, and works
 * as before until a start date is set (the bills plan's "Done when").
 *
 * The books are the bank fixture's whole story, through September 30, 2027:
 * the ledger's year, invoicing, expenses and the bank. The migrations of bills,
 * and those of schedules that came after them, are then rolled back, which
 * leaves the schema the version before bills had (its committed fingerprint
 * says so), and "php artisan migrate" puts them all on, as an upgrade does.
 *
 * What this does NOT show: the books are written by today's services, not by
 * the version before, and with the tables of bills in place while they are
 * written. Those services do not run without them: a posting to payables reads
 * payables_settings, and an expense recorded from a bank line reads
 * vendor_bills. So the test asserts that nothing of the story is in those
 * tables or those columns before they are taken away. The tables of schedules
 * came with the version after: nothing the story does reads them, and here they
 * are only shown to arrive empty and to stay so.
 *
 * PayablesOnlyThroughBillsTest has the old way of keeping and paying a bill on
 * small books, line by line, and PagesWithBillsTest the pages with no start
 * date; here the same is done on books that were upgraded.
 */
class UpgradeFromBeforeBillsTest extends TestCase
{
    use ComparesLarkspurBillsReadings;
    use RecordsBills;
    use RunsOnEngines;
    use StagesLarkspurBank;

    /** database/schema-fingerprint.json as the version before bills has it. */
    private const FINGERPRINT_BEFORE = '826cf105ef116e7724d60030b5d54e826405ad60c786dd81779fa3b17a8dadd0';

    /** Every migration since, in the order they run: those of bills, and those of schedules. */
    private const MIGRATIONS = [
        '2026_12_26_100000_add_vendor_terms_days_to_contacts_table',
        '2026_12_26_100100_create_payables_settings_table',
        '2026_12_26_100200_create_vendor_bills_tables',
        '2026_12_26_100300_create_vendor_credits_tables',
        '2026_12_26_100400_create_bill_payments_table',
        '2026_12_26_100500_create_bill_applications_table',
        '2026_12_26_100600_create_vendor_credit_refunds_tables',
        '2026_12_27_100000_create_schedules_tables',
        '2026_12_27_100100_create_schedule_occurrences_table',
        '2026_12_27_100200_add_reverse_on_to_journal_drafts_table',
    ];

    private const NEW_TABLES = ['bill_applications', 'bill_payments', 'payables_settings', 'schedule_lines', 'schedule_occurrences', 'schedules', 'vendor_bill_lines', 'vendor_bills', 'vendor_credit_draws', 'vendor_credit_lines', 'vendor_credit_refunds', 'vendor_credits'];

    /** Every column an upgrade adds to a table that was there. */
    private const NEW_COLUMNS = ['contacts' => ['vendor_terms_days'], 'journal_drafts' => ['reverse_on']];

    private const FROM = '2027-01-01';

    private const TO = '2027-09-30';

    public function test_books_from_before_bills_upgrade_unchanged_and_work_as_before_until_a_start_date_is_set(): void
    {
        $this->readTheBankFixture();
        $this->replayLarkspurExpenses();
        $this->replayTheBank(null, end($this->bank['events'])['key']);

        // These read the tables of bills too, so they can be read only while those are there: before they are taken away, and after the upgrade.
        $this->assertNothingOfBills('the story');
        $withTheTables = $this->readingsThatAskForBills();

        $this->takeTheMigrationsOfBillsDown();
        $columns = $this->columns();
        $rows = $this->everyRow();
        $files = $this->filesKept();
        $readings = $this->readingsOfBefore();
        $this->assertTheSnapshotIsOfWholeBooks($rows, $files, $readings);

        [$exit, $output] = $this->artisanRun('migrate', ['--force' => true]);
        $this->assertSame(0, $exit, $output);

        $this->assertTheSchemaOnlyGained($columns);
        $this->assertEveryRowIsThere($rows);
        $this->assertNothingOfBills('the upgrade');
        $this->assertSame($files, $this->filesKept(), 'the files of the data folder: settings, stored PDFs and receipts');

        foreach (['before the upgrade' => [$readings, $this->readingsOfBefore()], 'before the tables were taken away' => [$withTheTables, $this->readingsThatAskForBills()]] as $when => [$were, $are]) {
            foreach ($were as $name => $was) {
                $this->assertSame($was, $are[$name], "{$name}, as {$when}");
            }
        }

        $this->assertTheEarlierFixturesFigures();
        $this->assertStringNotContainsStringIgnoringCase('bill', $this->assertTheBooksCheck('after the upgrade'));

        // Migrating again finds nothing to do.
        $rows = $this->everyRow();
        [$exit, $output] = $this->artisanRun('migrate', ['--force' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->everyRow(), 'a second migrate changes nothing');

        $this->assertWhatAnOwnerDidIsTakenAsBefore();
        $this->assertBillsAskForAStartDate();
        $this->assertNothingOfBills('the days after the upgrade');
        $this->assertStringNotContainsStringIgnoringCase('bill', $this->assertTheBooksCheck('the days after the upgrade'));
    }

    private function takeTheMigrationsOfBillsDown(): void
    {
        [$exit, $output] = $this->artisanRun('migrate:rollback', ['--step' => count(self::MIGRATIONS), '--force' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame([], DB::table('migrations')->where('migration', '>=', self::MIGRATIONS[0])->pluck('migration')->all());
        $this->assertSame(self::FINGERPRINT_BEFORE, SchemaFingerprint::hash(SchemaFingerprint::describe(DB::connection())), 'the schema of the version before bills');
        $this->assertSame([], array_intersect(self::NEW_TABLES, array_keys($this->columns())));
    }

    /** No table of bills or of schedules holds a row, no vendor has terms, payables have no start date, no draft is to be reversed and nothing is due. */
    private function assertNothingOfBills(string $after): void
    {
        foreach (self::NEW_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), "{$table} after {$after}");
        }

        $this->assertSame(0, DB::table('contacts')->whereNotNull('vendor_terms_days')->count(), "a vendor's terms after {$after}");
        $this->assertNull(app(PayablesSettings::class)->startDate(), "the payables start date after {$after}");
        $this->assertSame(0, DB::table('journal_drafts')->whereNotNull('reverse_on')->count(), "a draft to be reversed after {$after}");
        $this->assertSame([], app(DueList::class)->on('2027-12-31'), "what is due after {$after}");
    }

    /**
     * A comparison of nothing with nothing would pass too.
     *
     * @param  array<string, list<array<string, mixed>>>  $rows
     * @param  array<string, string>  $files
     * @param  array<string, mixed>  $readings
     */
    private function assertTheSnapshotIsOfWholeBooks(array $rows, array $files, array $readings): void
    {
        $counts = $this->expected['counts'];
        $this->assertSame([$counts['entries'], $counts['bank_lines'], $counts['matches']], [count($rows['ledger_entries']), count($rows['bank_lines']), count($rows['bank_matches'])]);

        foreach (['activity_history', 'applications', 'bank_rules', 'contacts', 'credit_notes', 'customer_payments', 'customer_refunds', 'deposits', 'expenses', 'invoices', 'invoicing_settings', 'journal_drafts', 'lock_changes', 'receipts', 'reconciliations', 'sales_tax_rates', 'sequences', 'transfers', 'users', 'voids', 'write_offs'] as $table) {
            $this->assertNotSame([], $rows[$table], "{$table} holds rows to compare");
        }

        $this->assertArrayHasKey('settings.json', $files);
        $this->assertGreaterThanOrEqual(count($rows['receipts']), count($files) - 1);
        $this->assertSame([], array_keys(array_filter($readings, static fn (mixed $reading): bool => in_array($reading, ['', null], true))), 'every reading says something');
        $this->assertCount(4, $readings['finished statements']);
    }

    /** @return array<string, list<string>> each table's columns, in order */
    private function columns(): array
    {
        $columns = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
            $columns[$table['name']] = Schema::getColumnListing($table['name']);
        }

        ksort($columns);

        return $columns;
    }

    /** @return array<string, list<array<string, mixed>>> every row of every table, by its key */
    private function everyRow(): array
    {
        $rows = [];

        foreach ($this->columns() as $table => $columns) {
            $query = DB::table($table);

            foreach (collect(Schema::getIndexes($table))->firstWhere('primary', true)['columns'] ?? $columns as $column) {
                $query->orderBy($column);
            }

            $rows[$table] = $query->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    /** @return array<string, string> each file of the data folder, logs left out => its SHA-256 */
    private function filesKept(): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dataDirectory(), FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($this->dataDirectory()) + 1));

            if ($file->isFile() && ! str_ends_with($name, '.log')) {
                $files[$name] = (string) hash_file('sha256', $file->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    /** @param array<string, list<string>> $before */
    private function assertTheSchemaOnlyGained(array $before): void
    {
        $after = $this->columns();
        $this->assertSame(self::NEW_TABLES, array_values(array_diff(array_keys($after), array_keys($before))), 'the tables an upgrade adds');
        $this->assertSame([], array_diff(array_keys($before), array_keys($after)), 'no table is gone');

        foreach ($before as $table => $columns) {
            $this->assertSame([...$columns, ...self::NEW_COLUMNS[$table] ?? []], $after[$table], "the columns of {$table}");
        }

        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);
    }

    /** @param array<string, list<array<string, mixed>>> $before */
    private function assertEveryRowIsThere(array $before): void
    {
        $after = $this->everyRow();

        // The two tables that say what was migrated gain what says so, and keep the rest.
        $migrated = array_splice($after['migrations'], count($before['migrations']));
        $this->assertSame(self::MIGRATIONS, array_column($migrated, 'migration'));
        $recorded = array_splice($after[SchemaFingerprint::TABLE], count($before[SchemaFingerprint::TABLE]));
        $this->assertCount(1, $recorded);
        $this->assertSame(SchemaFingerprint::parseFile((string) file_get_contents(database_path('schema-fingerprint.json')))['fingerprint'], $recorded[0]['fingerprint']);

        foreach (self::NEW_COLUMNS as $table => $columns) {
            foreach ($after[$table] as $index => $row) {
                $this->assertSame(array_fill_keys($columns, null), array_intersect_key($row, array_flip($columns)), "{$table}: a new column is empty in every row");
                $after[$table][$index] = array_diff_key($row, array_flip($columns));
            }
        }

        foreach ($before as $table => $rows) {
            $this->assertSame($rows, $after[$table], "the rows of {$table}");
        }
    }

    /** @return array<string, mixed> what an owner reads that today's code can read without the tables of bills */
    private function readingsOfBefore(): array
    {
        $statements = Reconciliation::query()->orderBy('id')->get();

        return self::plain([
            'the trial balance' => app(TrialBalance::class)->on(self::TO)->csv(),
            'the income statement' => app(IncomeStatement::class)->between(self::FROM, self::TO)->csv(),
            'the balance sheet' => app(BalanceSheet::class)->on(self::TO)->csv(),
            'the general ledger' => app(GeneralLedger::class)->between(self::FROM, self::TO)->csv(),
            'the journal' => app(Journal::class)->between(self::FROM, self::TO)->csv(),
            'by contact' => app(ByContact::class)->on(self::TO)->csv(),
            'receivables aging' => app(Receivables::class)->agingOn(self::TO)->csv(),
            'the sales tax summary' => app(SalesTaxSummary::class)->between(self::FROM, self::TO),
            'transfers' => app(TransferList::class)->read(showVoids: true),
            'what the cards are owed' => app(CardAccounts::class)->on(self::TO),
            'undeposited funds' => app(UndepositedFunds::class)->on(self::TO),
            'the accounts at the bank' => app(AccountsAtTheBank::class)->all(),
            'reconciled through' => app(StatementReading::class)->accounts(),
            'finished statements' => $statements->map(static fn (Reconciliation $statement): ?string => app(StatementReading::class)->report($statement)?->csv())->all(),
            'the statements\' check' => app(StatementCheck::class)->run(),
            'the invoices\' and credit notes\' check' => [app(DocumentsCheck::class)->run(), app(DocumentsCheck::class)->unused()],
            'the receipts\' check' => [app(ReceiptsCheck::class)->run(), app(ReceiptsCheck::class)->unused()],
        ]);
    }

    /** @return array<string, mixed> what an owner reads that today's code reads the tables of bills for as well */
    private function readingsThatAskForBills(): array
    {
        $filter = new ExpenseFilter(self::FROM, self::TO, showVoids: true);

        return self::plain([
            'the expenses list' => app(ExpenseList::class)->read($filter),
            'the expenses list\'s CSV file' => app(ExpenseList::class)->csv($filter),
            'Year totals, 2026' => app(PaidToVendors::class)->in(2026),
            'Year totals, 2027' => app(PaidToVendors::class)->in(2027),
            'money out' => app(MoneyOut::class)->on(self::TO),
            'the vendors list' => app(VendorReading::class)->all(self::TO),
            'each vendor\'s page' => Contact::query()->where('is_vendor', true)->orderBy('id')->get()->map(static fn (Contact $vendor): array => app(VendorReading::class)->page($vendor, self::FROM, self::TO, self::TO))->all(),
            'the ledger check' => $this->artisanRun('anvil:ledger:check'),
            'the documents check' => $this->artisanRun('anvil:documents:check'),
        ]);
    }

    /** A reading as plain values, a row it names by its id (the rows are compared on their own). */
    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Money => $value->minor(),
            $value instanceof Model => [$value::class, $value->getKey()],
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('c'),
            is_iterable($value) => array_map(self::plain(...), is_array($value) ? $value : iterator_to_array($value)),
            is_object($value) => array_map(self::plain(...), get_object_vars($value)),
            default => $value,
        };
    }

    /** The upgraded books against the figures the earlier fixtures were given when there were no bills. */
    private function assertTheEarlierFixturesFigures(): void
    {
        $expenses = self::expensesExpected();

        // Invoicing's ledgers do not say each line's own memo, so they are not in the shape compared here; the general ledger was compared whole above.
        foreach ([['ledgers' => []] + self::invoicingExpected(), $expenses, $this->expected] as $fixture) {
            $this->assertTheReports($fixture);
        }

        $this->assertPaidInTheYear([2026 => $expenses['paid_to_vendors'][2026]]);

        foreach ($expenses['expenses_list'] as $label => $want) {
            $list = app(ExpenseList::class)->read(new ExpenseFilter($want['from'], $want['to']));
            $this->assertSame([$want['count'], $want['total'], 0, 0], [$list->count, $list->total->minor(), $list->ofBills['bill_payments']->minor(), $list->ofBills['credits_refunded']->minor()], "the expenses of {$label}");
        }

        $through = array_map(static fn (array $row): string => $row['end_date'], array_column($this->expected['reconciliations'], null, 'account'));
        $this->assertEquals($through, array_column(array_map(static fn (array $row): array => ['code' => $row['account']->code, 'through' => $row['reconciled_through']], app(StatementReading::class)->accounts()), 'through', 'code'));
    }

    /** What the write moves: account code => cents, plus a debit. @param array<string, int> $moves */
    private function assertMoves(array $moves, string $what, Closure $write): mixed
    {
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();
        $standing = static function () use ($codes): array {
            $of = [];

            foreach (app(Balances::class)->trialBalance('2027-10-04') as $id => $balance) {
                $of[(string) $codes[$id]] = $balance->minor();
            }

            return $of;
        };
        $before = $standing();
        $made = $write();
        $moved = [];

        foreach ($standing() + array_fill_keys(array_keys($before), 0) as $code => $now) {
            $moved[$code] = $now - ($before[$code] ?? 0);
        }

        $moved = array_filter($moved);
        ksort($moved);
        ksort($moves);
        $this->assertSame($moves, $moved, $what);

        return $made;
    }

    /** One of each of these, on October 4, 2027, each taken and posted as it was before there were bills. */
    private function assertWhatAnOwnerDidIsTakenAsBefore(): void
    {
        $this->travelTo('2027-10-04 12:00:00');
        $today = ['expense_date' => '2027-10-04', 'account_id' => $this->accountId('1010'), 'method' => 'other'];
        $drafts = [];
        $owed = fn (string $vendor): LedgerEntry => app(JournalDrafts::class)->post(app(JournalDrafts::class)->create('2027-10-04', 'A bill kept the old way', [
            ['account_id' => $this->accountId('6100'), 'amount_minor' => 15000, 'contact_id' => $this->customerIds[$vendor]],
            ['account_id' => $this->accountId('2100'), 'amount_minor' => -15000, 'contact_id' => $this->customerIds[$vendor]],
        ]));

        // A bill, the old way: owed by a journal entry on payables, paid by an expense on payables.
        $this->assertMoves(['6100' => 15000, '2100' => -15000], 'a journal entry on payables', fn () => $owed('keyline'));
        $this->assertSame([['Keyline Parts Supply', 15000]], array_map(static fn (array $row): array => [$row['contact'], $row['amount']->minor()], app(ByContact::class)->on('2027-10-04')->payables['rows']));
        $this->assertMoves(['2100' => 15000, '1010' => -15000], 'an expense on payables', fn () => $this->recordExpense($this->expenseForm(['amount_minor' => 15000] + $today, [['2100', 15000]]), 'upgraded: pays it'));
        $this->assertSame([], app(ByContact::class)->on('2027-10-04')->payables['rows']);

        // The rest of what money went out for, and what came back.
        $expense = $this->assertMoves(['5010' => 5000, '1010' => -5000], 'an expense', fn () => $this->recordExpense($this->expenseForm($today), 'upgraded: an expense'));
        $this->assertMoves(['5010' => -5000, '1010' => 5000], 'its void', fn () => $this->voidOf($expense, '2027-10-04'));
        $this->assertMoves(['5010' => -2000, '1010' => 2000], 'a vendor refund', fn () => $this->recordRefund($this->expenseForm(['amount_minor' => 2000] + $today), 'upgraded: a refund'));
        $this->assertMoves(['2100' => -1000, '1010' => 1000], 'a vendor refund on payables', fn () => $this->recordRefund($this->expenseForm(['amount_minor' => 1000] + $today, [['2100', 1000]]), 'upgraded: a refund on payables'));
        $this->assertMoves(['2100' => 1000, '1010' => -1000], 'and what it leaves owed, paid', fn () => $this->recordExpense($this->expenseForm(['amount_minor' => 1000] + $today, [['2100', 1000]]), 'upgraded: pays that'));
        $this->assertMoves(['2010' => 10000, '1010' => -10000], 'a transfer', fn () => $this->recordTransfer($this->transferForm(['transfer_date' => '2027-10-04']), 'upgraded: a transfer'));
        $this->collectTax(504, '2027-10-04', 1);
        $this->assertMoves(['2200' => 504, '1010' => -504], 'a sales tax payment', fn () => $this->recordTaxPayment($this->taxForm(['expense_date' => '2027-10-04', 'tax_from' => '2027-07-01', 'tax_to' => '2027-09-30']), 'upgraded: tax'));

        // An invoice like the fixture's last, and a payment of both, one of them through undeposited funds.
        $last = array_column($this->bank['events'], null, 'key')['inv-1059'];
        $total = array_column($this->expected['invoices'], 'total', 'key')['inv-1059'];
        $this->assertMoves(['1200' => $total, '4010' => -$total], 'an invoice', fn () => $this->replayEvent(['key' => 'upgraded: an invoice', 'draft' => 999, 'date' => '2027-10-04', 'done_on' => '2027-10-04'] + array_diff_key($last, ['drafted_on' => true]), $drafts));

        foreach (['inv-1059' => '1010', 'upgraded: an invoice' => '1050'] as $invoice => $account) {
            $this->assertMoves([$account => $total, '1200' => -$total], "a payment of {$invoice}", fn () => $this->replayEvent([
                'key' => "upgraded: pays {$invoice}", 'type' => 'payment', 'contact' => $last['contact'], 'date' => '2027-10-04', 'done_on' => '2027-10-04', 'amount' => $total, 'method' => 'check', 'reference' => '901',
                'account' => $account, 'applications' => [['invoice' => $invoice, 'amount' => $total]], 'keep_credit' => false,
            ], $drafts));
        }

        $this->assertMoves(['1010' => $total, '1050' => -$total], 'a deposit', fn () => $this->depositFromTheFixture(['key' => 'upgraded: a deposit', 'date' => '2027-10-04', 'account' => '1010', 'payments' => ['upgraded: pays upgraded: an invoice'], 'lines' => [], 'memo' => null]));

        // A bank line recorded as an expense: asked first, with nothing said of bills.
        $line = app(BankImports::class)->type($this->accountId('1010'), [['date' => '2027-10-04', 'description' => 'KEYLINE PARTS SUPPLY', 'check_number' => null, 'amount_minor' => -4200]], new ImportTicks, md5('upgraded: a line'))->import?->lines()->sole();
        $service = app(BankRecordings::class);
        $form = ['contact_id' => $this->customerIds['keyline'], 'lines' => [['account_id' => $this->accountId('5010'), 'amount_minor' => 4200, 'memo' => null]]] + $service->startingForm($line, RecordAs::Expense);
        $asked = $service->preview($line, RecordAs::Expense, $form, 0);
        $this->assertSame([[], []], [$asked['refusals'], $asked['notices']]);
        $match = $this->assertMoves(['5010' => 4200, '1010' => -4200], 'a bank line recorded as an expense', fn () => $service->record($line, RecordAs::Expense, $form, 0));
        $this->assertSame('expense', $match->document_type);

        // A vendor owed the old way is retired as before: only what its bills say would stop it.
        $this->assertMoves(['6100' => 15000, '2100' => -15000], 'a second bill the old way', fn () => $owed('ashgrove'));
        $this->assertNotNull(app(Contacts::class)->retire($this->customerIds['ashgrove'])->retired_at);
    }

    /** Using a credit, a refund of one and a payment run each need a bill or a credit that is there already, and neither can be. */
    private function assertBillsAskForAStartDate(): void
    {
        foreach ([
            'a bill' => fn () => $this->recordBill($this->billForm(['bill_date' => '2027-10-04']), 'upgraded: a bill'),
            'a carried-in bill' => fn () => $this->carryInABill(['bill_date' => '2027-09-20'], 'upgraded: a carried-in bill'),
            'a carried-in credit' => fn () => $this->carryInACredit(['credit_date' => '2027-09-20'], 'upgraded: a carried-in credit'),
            'a vendor credit' => fn () => $this->recordCredit($this->creditForm(['credit_date' => '2027-10-04']), 'upgraded: a credit'),
            'a bill payment' => fn () => $this->payBills($this->billPaymentForm(['payment_date' => '2027-10-04', 'keep_credit' => true]), 'upgraded: a payment'),
        ] as $what => $write) {
            $this->assertRefusedFor([Reasons::NO_PAYABLES_START_DATE], $write, $what);
        }
    }
}
