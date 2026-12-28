<?php

namespace Tests\Feature\Recurring;

use App\Contacts\Contacts;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Items;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Reversal;
use App\Models\InvoiceDraft;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueList;
use App\Recurring\Schedules;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesSchedules;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * What is due (App\Recurring\DueList), on small books: which dates, in which
 * order, as which attempt; when an answer stands and when it has fallen, with
 * real documents behind answers the test writes; the date a document would
 * take; the amount; and what is to be repaired. The recurring fixture's days are
 * LarkspurSchedulesTest's.
 */
class DueListTest extends TestCase
{
    use MakesSchedules;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
    }

    public function test_every_date_up_to_the_day_is_due_by_date_and_then_by_schedule(): void
    {
        $this->makeSchedule('bill', ['first_date' => '2027-03-10']);
        $this->makeSchedule('journal', ['first_date' => '2027-04-10', 'every' => 2]);
        $this->makeSchedule('expense', ['first_date' => '2027-04-26', 'every' => 2, 'unit' => 'week']);

        $this->assertSame([], $this->due('2027-03-09'));
        $this->assertSame([['Rent', '2027-03-10', 1]], $this->due('2027-03-10'), 'the day itself counts, and a schedule made later counts from its first date');
        $this->assertSame([
            ['Rent', '2027-03-10', 1], ['Rent', '2027-04-10', 1], ['Insurance used', '2027-04-10', 1], ['Hosting', '2027-04-26', 1], ['Rent', '2027-05-10', 1], ['Hosting', '2027-05-10', 1],
        ], $this->due());
    }

    public function test_an_ended_schedule_keeps_what_was_not_answered_and_a_retired_one_has_nothing(): void
    {
        $this->makeSchedule('bill', ['first_date' => '2027-01-10', 'last_date' => '2027-02-10']);
        $twice = $this->makeSchedule('journal', ['first_date' => '2027-02-20', 'times' => 2]);
        $this->assertSame([['Rent', '2027-01-10', 1], ['Rent', '2027-02-10', 1], ['Insurance used', '2027-02-20', 1], ['Insurance used', '2027-03-20', 1]], $this->due());

        // A skipped date is one of the two.
        $this->answer($twice, '2027-02-20', ScheduleOccurrence::SKIPPED);
        $this->assertSame([['Rent', '2027-01-10', 1], ['Rent', '2027-02-10', 1], ['Insurance used', '2027-03-20', 1]], $this->due());

        app(Schedules::class)->retire($twice, 1);
        $this->assertSame([['Rent', '2027-01-10', 1], ['Rent', '2027-02-10', 1]], $this->due());
    }

    public function test_a_bill_answers_its_date_until_it_is_void_and_the_next_attempt_after(): void
    {
        $schedule = $this->makeSchedule();
        $this->assertSame([['Rent', '2027-05-05', 1]], $this->due());

        $first = $this->recordBill($this->billForm(), 'the first');
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::MADE, 'vendor_bill', $first->id);
        $this->assertSame([], $this->due());
        // An expense of the same number, void, is no bill.
        $this->voidOf($this->recordExpense($this->expenseForm(), 'an expense'));
        $this->assertSame([], $this->due());

        $this->voidBill($first);
        $this->assertSame([['Rent', '2027-05-05', 2]], $this->due());

        $second = $this->recordBill($this->billForm(), 'the second');
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::MADE, 'vendor_bill', $second->id, 2);
        $this->assertSame([], $this->due());
        $this->voidBill($second);
        $this->assertSame([['Rent', '2027-05-05', 3]], $this->due());
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::SKIPPED, attempt: 3);
        $this->assertSame([], $this->due(), 'and a skip is final');
    }

    public function test_an_expense_linked_or_made_answers_its_date_until_it_is_void(): void
    {
        $schedule = $this->makeSchedule('expense');
        $expense = $this->recordExpense($this->expenseForm(), 'an expense');
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::LINKED, 'expense', $expense->id);
        $this->assertSame([], $this->due());
        $this->voidOf($expense);
        $this->assertSame([['Hosting', '2027-05-05', 2]], $this->due());
    }

    public function test_an_invoices_draft_answers_until_it_is_discarded_or_its_invoice_is_void(): void
    {
        $this->useInvoicing();
        $schedule = $this->makeSchedule('invoice');
        $make = fn (): InvoiceDraft => app(InvoiceDrafts::class)->create(['contact_id' => $this->customer()->id, 'issue_date' => '2027-05-10', 'lines' => [['item_id' => $this->tuning->id, 'quantity' => '1']]]);

        $discarded = $make();
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::MADE, 'invoice_draft', $discarded->id);
        $this->assertSame([], $this->due());
        app(InvoiceDrafts::class)->discard($discarded);
        $this->assertSame([['Monthly tuning', '2027-05-05', 2]], $this->due());

        $draft = $make();
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::MADE, 'invoice_draft', $draft->id, 2);
        $this->assertSame([], $this->due(), 'a draft');
        $invoice = app(Invoices::class)->issue($draft);
        $this->assertSame([], $this->due(), 'issued');
        app(DocumentVoids::class)->voidInvoice($invoice, '2027-05-10', 'Not wanted', md5('void'));
        $this->assertSame([['Monthly tuning', '2027-05-05', 3]], $this->due(), 'void');
    }

    public function test_an_entrys_draft_answers_until_it_is_discarded_and_stays_answered_when_the_entry_is_reversed(): void
    {
        $schedule = $this->makeSchedule('journal');
        $lines = [['account_id' => $this->accountId('6020'), 'amount_minor' => 5350], ['account_id' => $this->accountId('1300'), 'amount_minor' => -5350]];
        $drafts = app(JournalDrafts::class);

        $discarded = $drafts->create('2027-05-05', 'Insurance used', $lines);
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::MADE, 'journal_draft', $discarded->id);
        $this->assertSame([], $this->due());
        $drafts->discard($discarded);
        $this->assertSame([['Insurance used', '2027-05-05', 2]], $this->due());

        $draft = $drafts->create('2027-05-05', 'Insurance used', $lines);
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::MADE, 'journal_draft', $draft->id, 2);
        $entry = $drafts->post($draft);
        $this->assertSame([], $this->due(), 'posted');
        app(Reversal::class)->reverse($entry, '2027-05-10');
        $this->assertSame([], $this->due(), 'reversed');
    }

    public function test_a_later_draft_that_was_given_a_discarded_ones_number_does_not_answer_for_it(): void
    {
        $schedule = $this->makeSchedule('journal');
        $draft = app(JournalDrafts::class)->create('2027-05-05', 'Insurance used', []);
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::MADE, 'journal_draft', $draft->id);
        $this->assertSame([], $this->due());

        app(JournalDrafts::class)->discard($draft);
        $this->travelTo('2027-05-11 12:00:00');
        $other = app(JournalDrafts::class)->create('2027-05-11', 'Something else', []);
        DB::table('journal_drafts')->where('id', $other->id)->update(['id' => $draft->id]);

        $this->assertSame([['Insurance used', '2027-05-05', 2]], $this->due());
    }

    public function test_a_date_in_closed_books_is_offered_the_first_open_one(): void
    {
        $this->makeSchedule('bill', ['first_date' => '2027-04-10']);
        $read = static fn (): array => array_map(static fn ($line): array => [$line->dueDate, $line->offeredDate, $line->dateMoved()], app(DueList::class)->on('2027-05-10'));

        $this->assertSame([['2027-04-10', '2027-04-10', false], ['2027-05-10', '2027-05-10', false]], $read());
        app(Lock::class)->close('2027-04-30');
        $this->assertSame([['2027-04-10', '2027-05-01', true], ['2027-05-10', '2027-05-10', false]], $read());
    }

    public function test_the_amount_is_what_the_schedule_says_now_or_empty(): void
    {
        $amounts = static fn (): array => array_map(static fn ($line): ?string => $line->amount?->toPlainString(), app(DueList::class)->on('2027-05-10'));
        $bill = $this->makeSchedule('bill', [], [['6010', 85000], ['6050', -500]]);
        $this->makeSchedule('expense', [], [['6060', 1000], ['6050', null]]);
        $this->makeSchedule('journal', [], [['6020', 5000], ['6050', 350], ['1300', -5350]]);
        $this->makeSchedule('invoice', ['lines' => [['item_id' => $this->tuning->id, 'quantity' => '1.5']]]);
        $this->makeSchedule('invoice', ['lines' => [['item_id' => $this->tuning->id, 'quantity' => null]]]);
        $this->assertSame(['845.00', null, '53.50', '247.50', null], $amounts());

        // A change reaches a date that is due already.
        app(Schedules::class)->change($bill, 1, $this->scheduleForm('bill', [], [['6010', 90000]]));
        $this->assertSame('900.00', $amounts()[0]);
    }

    public function test_what_is_to_be_repaired_is_named_once_and_the_date_stays_listed(): void
    {
        $chart = app(ChartOfAccounts::class);
        $office = $chart->create(['code' => '6055', 'name' => 'Postage', 'type' => 'expense', 'subtype' => 'expense', 'contra' => false, 'role' => null])->id;
        $card = $chart->create(['code' => '2015', 'name' => 'Old card', 'type' => 'liability', 'subtype' => 'credit_card', 'contra' => false, 'role' => null])->id;
        $income = $chart->create(['code' => '4090', 'name' => 'Lessons', 'type' => 'income', 'subtype' => 'income', 'contra' => false, 'role' => null])->id;
        $customer = app(Contacts::class)->create(['name' => 'Tamarack Lodge', 'is_customer' => true, 'is_vendor' => false]);

        $this->makeSchedule('bill', [], [['6055', 100], ['6010', 200], ['6055', 300]]);
        $this->makeSchedule('expense', ['account_id' => $card]);
        $this->makeSchedule('journal', [], [['6055', 100], ['1300', -100]]);
        $this->makeSchedule('invoice', ['contact_id' => $customer->id, 'lines' => [['item_id' => $this->tuning->id, 'account_id' => $income, 'quantity' => '1']]]);
        $names = fn (): array => array_map(self::names(...), app(DueList::class)->on('2027-05-10'));
        $this->assertSame([[], [], [], []], $names());

        foreach ([$office, $card, $income] as $account) {
            $chart->retire($account);
        }

        $this->assertSame([['6055 Postage'], ['2015 Old card'], ['6055 Postage'], ['4090 Lessons']], $names());

        app(Contacts::class)->retire($this->vendor('Cedar Lane Properties'));
        app(Contacts::class)->retire($this->vendor());
        app(Contacts::class)->retire($customer);
        $this->assertSame([['Cedar Lane Properties', '6055 Postage'], ['Keyline Parts Supply', '2015 Old card'], ['6055 Postage'], ['Tamarack Lodge', '4090 Lessons']], $names());
        $this->assertSame([Reasons::VENDOR_RETIRED, Reasons::RETIRED_ACCOUNT], array_map(static fn ($repair): string => $repair->refusal->reason, app(DueList::class)->on('2027-05-10')[0]->toRepair));

        $chart->restore($office);
        app(Contacts::class)->restore($this->vendor('Cedar Lane Properties'));
        $this->assertSame([], $names()[0]);
    }

    public function test_a_retired_item_and_a_retired_contact_on_an_entrys_line_need_no_repair(): void
    {
        $form = $this->scheduleForm('journal');
        $form['lines'][0]['contact_id'] = $this->vendor()->id;
        app(Schedules::class)->create('journal', $form);
        $this->makeSchedule('invoice');

        app(Contacts::class)->retire($this->vendor());
        app(Items::class)->retire($this->tuning);
        $this->assertSame([[], []], array_map(self::names(...), app(DueList::class)->on('2027-05-10')), 'posting takes the contact, and a line keeps its own copy of the item');
    }

    public function test_reading_it_writes_nothing_holds_no_schedule_and_asks_no_more_for_more_dates(): void
    {
        foreach (['bill', 'expense', 'journal'] as $kind) {
            $this->makeSchedule($kind, ['first_date' => '2027-01-05']);
        }

        $this->answer(Schedule::query()->firstOrFail(), '2027-01-05', ScheduleOccurrence::SKIPPED);
        $this->showLocksInQueries();
        $queries = static function (string $day): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(DueList::class)->on($day);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $before = $this->rowsWritten();

        $few = $queries('2027-02-28');
        $this->assertSame($few, $queries('2029-12-31'));
        // The lock date is read as every page reads it, and no row of a schedule is held.
        DB::transaction(fn () => $this->assertSame(['lock_changes'], array_column($this->locksOf(fn () => app(DueList::class)->on('2027-05-10')), 0)));
        $this->assertSame($before, $this->rowsWritten());
    }

    /** Invoicing begun on these books, so that a draft can be issued. */
    private function useInvoicing(): void
    {
        app(InvoicingSettings::class)->change(['terms_days' => 30, 'note' => null, 'start_date' => '2027-02-01']);
    }
}
