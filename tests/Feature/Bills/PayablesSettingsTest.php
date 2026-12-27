<?php

namespace Tests\Feature\Bills;

use App\Bills\PayablesSettings;
use App\History\Action;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use App\Models\PayablesSetting;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\Support\ShowsLocksInQueries;
use Tests\Support\StartsASecondWriter;
use Tests\Support\WritesBillRows;
use Tests\TestCase;

/**
 * The payables start date (App\Bills\PayablesSettings): not set until it is
 * given, by the rules of the invoicing start date, changed and taken away
 * freely until a document of bills exists, and fixed from then on. A change
 * holds the ledger before its own row, so a posting to payables and a new
 * start date happen one at a time (seen with two processes on MySQL and
 * MariaDB, and in the queries on every engine).
 */
class PayablesSettingsTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;
    use ShowsLocksInQueries;
    use StartsASecondWriter;
    use WritesBillRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function settings(): PayablesSettings
    {
        return app(PayablesSettings::class);
    }

    /** $50.00 owed to Keyline for parts, by an entry of its own source. */
    private function owe(string $date, int $source = 1): LedgerEntry
    {
        return app(Posting::class)->post(new EntryInput(new Source('for_the_tests', $source, 'posted'), $date, 'A bill the old way', 'journal', [
            new LineInput($this->accountId('5010'), 5000, $this->vendor()->id), new LineInput($this->accountId('2100'), -5000, $this->vendor()->id),
        ]));
    }

    public function test_it_is_not_set_until_it_is_given_and_each_change_has_a_history_line(): void
    {
        $this->assertNull($this->settings()->startDate());
        $this->assertNull($this->settings()->startDate(locking: true));
        $this->assertSame('2026-01-01', $this->settings()->suggestedStartDate(), 'the books\' start until one is set');
        $this->assertSame(0, PayablesSetting::query()->count(), 'reading writes nothing');

        $this->settings()->setStartDate(' 2027-05-01 ');
        $this->assertSame(['2027-05-01', '2027-05-01', '2027-05-01'], [$this->settings()->startDate(), $this->settings()->startDate(locking: true), $this->settings()->suggestedStartDate()]);
        $this->settings()->setStartDate('2027-05-01');
        $this->settings()->setStartDate('2027-04-01');
        $this->settings()->setStartDate('');
        $this->assertNull($this->settings()->startDate());

        $this->assertSame(PayablesSettings::ROW_ID, PayablesSetting::query()->sole()->id, 'one row');
        $this->assertSame([[null, '2027-05-01'], ['2027-05-01', '2027-04-01'], ['2027-04-01', null]], HistoryEntry::query()
            ->where('action', Action::PAYABLES_SETTINGS_CHANGED)->where('subject_type', Action::SUBJECT_PAYABLES)->where('subject_id', 1)->orderBy('id')->get()
            ->map(static fn (HistoryEntry $line): array => [$line->old_values['start_date'], $line->new_values['start_date']])->all(), 'the date it has writes nothing');
    }

    public function test_its_rules_are_the_invoicing_start_dates(): void
    {
        $this->assertRefusedFor([Reasons::DATE_INVALID], fn () => $this->settings()->setStartDate('2027-13-01'));
        $this->assertRefusedFor([Reasons::DATE_INVALID], fn () => $this->settings()->setStartDate('May 1'));
        // The fixture's books: started January 1, 2026, closed through December 31, 2026, with bills kept by journal entry until then.
        $this->assertRefusedFor([Reasons::BEFORE_BOOKS_START, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::START_DATE_BEFORE_PAYABLES], fn () => $this->settings()->setStartDate('2025-12-01'));
        $this->assertRefusedFor([Reasons::DATE_IN_CLOSED_BOOKS, Reasons::START_DATE_BEFORE_PAYABLES], fn () => $this->settings()->setStartDate((string) app(Lock::class)->closedThrough()));
        $this->assertNull($this->settings()->startDate());

        // The day after the last line on payables is the first that will do.
        $this->owe('2027-04-15');
        $refused = $this->assertRefusedFor([Reasons::START_DATE_BEFORE_PAYABLES], fn () => $this->settings()->setStartDate('2027-04-15'), 'on the day of a line');
        $this->assertStringContainsString('An entry on payables is dated April 15, 2027.', $refused->getMessage());
        $this->assertRefusedFor([Reasons::START_DATE_BEFORE_PAYABLES], fn () => $this->settings()->setStartDate('2027-02-01'), 'before a line');
        $this->settings()->setStartDate('2027-04-16');
        $this->assertSame('2027-04-16', $this->settings()->startDate());
    }

    public function test_the_opening_entrys_payables_do_not_hold_it_back(): void
    {
        // Only the opening entry: its payables are what is carried in.
        DB::table('ledger_lines')->whereIn('entry_id', DB::table('ledger_entries')->where('kind', '!=', 'opening')->select('id'))->where('account_id', $this->accountId('2100'))->delete();
        DB::table('lock_changes')->delete();
        $this->assertGreaterThan(0, DB::table('ledger_lines')->where('account_id', $this->accountId('2100'))->count());

        $this->assertSame('2026-01-01', (string) $this->settings()->setStartDate('2026-01-01')->start_date);
    }

    public function test_a_line_put_back_by_a_reversal_holds_it_back_too(): void
    {
        $entry = $this->owe('2027-02-15');
        $this->settings()->setStartDate('2027-03-01');
        app(Reversal::class)->reverse($entry->id, '2027-05-02', 'Entered by mistake');

        $this->assertRefusedFor([Reasons::START_DATE_BEFORE_PAYABLES], fn () => $this->settings()->setStartDate('2027-04-01'));
        $this->settings()->setStartDate('2027-05-03');
        $this->assertSame('2027-05-03', $this->settings()->startDate());
    }

    /** @return array<string, array{string}> */
    public static function documents(): array
    {
        return ['a bill' => ['vendor_bills'], 'a vendor credit' => ['vendor_credits'], 'a bill payment' => ['bill_payments'], 'a refund of a credit' => ['vendor_credit_refunds']];
    }

    #[DataProvider('documents')]
    public function test_it_is_fixed_once_one_document_exists(string $only): void
    {
        $this->writeBillRows();
        DB::table('vendor_credits')->update(['vendor_bill_id' => null]);

        // Leave one row of one table (a carried-in one where there is one), so each table is seen to fix it by itself.
        foreach (['vendor_credit_draws', 'vendor_credit_refunds', 'bill_applications', 'bill_payments', 'vendor_credit_lines', 'vendor_credits', 'vendor_bill_lines', 'vendor_bills'] as $table) {
            $rows = DB::table($table)->orderByDesc('id')->pluck('id');
            $keep = $table === $only ? $rows->last() : null;

            foreach ($rows as $id) {
                $id === $keep ?: DB::table($table)->where('id', $id)->delete();
            }
        }

        $this->assertSame(1, DB::table($only)->count());
        $refused = $this->assertRefusedFor([Reasons::START_DATE_FIXED], fn () => $this->settings()->setStartDate('2027-05-02'));
        $this->assertSame('The payables start date is fixed once a bill, a bill payment, a vendor credit or a carried-in item exists. It is May 1, 2027.', $refused->getMessage());
        $this->assertRefusedFor([Reasons::START_DATE_FIXED], fn () => $this->settings()->setStartDate(null), 'taking it away');
        $this->settings()->setStartDate('2027-05-01');

        DB::table($only)->delete();
        $this->assertSame('2027-05-20', (string) $this->settings()->setStartDate('2027-05-20')->start_date, 'nothing but the document held it');
    }

    public function test_the_ledger_is_held_before_the_settings_row(): void
    {
        $this->settings()->setStartDate('2027-05-01');
        $this->showLocksInQueries();

        $this->assertSame(['sequences', 'payables_settings', 'lock_changes'], array_column($this->locksOf(fn () => $this->settings()->setStartDate('2027-05-02')), 0));
        $this->assertSame([], $this->locksOf(fn () => $this->settings()->startDate()), 'a page that shows it locks nothing');
    }

    public function test_a_posting_to_payables_waits_for_a_new_start_date_and_is_refused_by_it(): void
    {
        $this->requireMysqlFamily();
        $vendor = $this->vendor()->id;

        DB::beginTransaction();
        $this->settings()->setStartDate('2027-05-01');
        $answer = $this->answerAfterCommitting(['do' => 'post', 'source_type' => 'for_the_tests', 'source' => 2, 'date' => '2027-05-05', 'memo' => 'A bill the old way', 'lines' => [
            [$this->accountId('5010'), 5000, $vendor], [$this->accountId('2100'), -5000, $vendor],
        ]]);

        $this->assertTheSecondWriterWasRefused([Reasons::PAYABLES_ONLY_THROUGH_BILLS], $answer, 'a posting behind a new start date');
    }
}
