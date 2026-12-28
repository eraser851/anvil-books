<?php

namespace Tests\Feature\Recurring;

use App\Invoicing\InvoiceDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Lock;
use App\Models\Expense;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueDates;
use App\Recurring\Schedules;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsRecurringForms;
use Tests\TestCase;

/**
 * What is due (mockups/books-0.12: due, due-may-be, due-repair, due-closed,
 * recurring-empty, skip, this-is-the-one, refused-old-window), and the two
 * answers that make nothing: a skip and "This is the one".
 */
class DuePagesTest extends TestCase
{
    use RunsOnEngines;
    use SendsRecurringForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
    }

    public function test_before_the_first_schedule_both_tabs_say_what_schedules_are_for(): void
    {
        foreach (['recurring', 'recurring.schedules'] as $tab) {
            $html = $this->page(route($tab));
            $this->assertPageSays($html, 'No schedules yet', 'Or start from an empty form', 'New bill schedule', 'New expense schedule', 'New invoice schedule', 'New journal entry schedule');
            $this->assertStringContainsString('href="'.route($tab).'"  aria-current="page"', str_replace('" aria-current', '"  aria-current', $html));
        }

        $this->assertPageSays($this->page(route('recurring.schedules.new')), 'Start from an empty form', 'New bill schedule');
    }

    public function test_each_kind_is_listed_with_its_date_its_amount_and_its_buttons(): void
    {
        $rent = $this->makeSchedule();
        $this->makeSchedule(Schedule::KIND_EXPENSE, ['first_date' => '2027-05-07', 'contact_id' => null, 'name' => "Owner's draw"], [['3020', null]]);
        $this->makeSchedule(Schedule::KIND_INVOICE, ['first_date' => '2027-05-08']);
        $this->makeSchedule(Schedule::KIND_JOURNAL, ['first_date' => '2027-05-09']);
        $html = $this->page(route('recurring'));

        $this->assertPageSays($html, '4 dates due on May 10, 2027', 'Due (4)', 'Two answers');
        $rows = $this->tableRows($html, 'What is due on May 10, 2027');
        $this->assertSame(['May 5, 2027', 'Rent Bill, Cedar Lane Properties', '850.00', 'Make it: Rent, May 5, 2027 Skip: Rent, May 5, 2027'], $rows[0]);
        $this->assertSame(['May 7, 2027', "Owner's draw Expense", 'Asked for'], array_slice($rows[1], 0, 3));
        $this->assertSame(['May 8, 2027', 'Monthly tuning Invoice, Pinecrest Senior Living', '165.00'], array_slice($rows[2], 0, 3));
        $this->assertSame(['May 9, 2027', 'Insurance used Journal entry', '53.50'], array_slice($rows[3], 0, 3));
        // A bill's opens a form; a draft is made by sending one.
        $this->assertStringContainsString('href="'.$this->at('recurring.make', $rent).'"', $html);
        $this->assertSame(2, substr_count($html, 'class="button primary small">Make it<span class="visually-hidden">: Monthly') + substr_count($html, 'class="button primary small">Make it<span class="visually-hidden">: Insurance'));
        $this->assertSame(2, preg_match_all('~<form method="post" action="[^"]*/make">~', $html));
    }

    public function test_when_nothing_is_due_the_next_date_is_said(): void
    {
        $this->makeSchedule(Schedule::KIND_BILL, ['first_date' => '2027-05-20']);
        $this->makeSchedule(Schedule::KIND_EXPENSE, ['first_date' => '2027-05-12']);
        $this->assertPageSays($this->page(route('recurring')), 'Nothing is due', 'The next date is May 12, 2027: Hosting. It is listed here from that day on.');

        foreach (Schedule::query()->get() as $schedule) {
            app(Schedules::class)->retire($schedule, 1);
        }

        $this->assertPageSays($this->page(route('recurring')), 'Nothing is due', 'No schedule has a date to come.');
    }

    public function test_a_line_to_repair_says_what_is_wrong_and_offers_the_schedule_in_place_of_making_it(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        app(ChartOfAccounts::class)->retire($this->accountId('6060'));
        $html = $this->page(route('recurring'));

        $this->assertPageSays($html, "It can't be made: 6060", 'was retired on May 10, 2027. Choose another account in the schedule, or bring the account back.');
        $this->assertSame(['Change the schedule: Hosting Skip: Hosting, May 5, 2027'], $this->buttons($html));
        $this->assertStringNotContainsString($this->at('recurring.make', $schedule), $html);

        // A draft that could only be refused later is refused now, and the list says why.
        $journal = $this->makeSchedule(Schedule::KIND_JOURNAL);
        app(ChartOfAccounts::class)->retire($this->accountId('6020'));
        $this->assertWritesNothing(function () use ($journal): void {
            $this->assertPageSays($this->drawn($this->post($this->at('recurring.make.store', $journal)), 409), "Nothing was made. It can't be made: 6020", 'Choose another account in the schedule');
        });

        // It can still be skipped.
        $this->post($this->at('recurring.skip.store', $schedule), ['reason' => ''])->assertRedirect(route('recurring'));
        $this->assertSame([['Insurance used', '2027-05-05', 1]], $this->due());
    }

    public function test_a_date_in_closed_books_is_offered_with_the_first_open_date(): void
    {
        app(Lock::class)->close('2027-04-30', 'Closed for the test');
        $this->makeSchedule(Schedule::KIND_BILL, ['first_date' => '2027-04-05']);
        $html = $this->page(route('recurring'));

        $this->assertPageSays($html, 'The books are closed through April 30, 2027. A date due before then is offered with the first open date.', 'April 5, 2027 is in closed books. It is offered dated May 1, 2027, the first open date.');
        $form = $this->openForm($this->at('recurring.make', Schedule::query()->sole(), '2027-04-05'));
        $this->assertSame('2027-05-01', $form['date']);
    }

    public function test_a_skip_is_asked_about_once_and_sent_twice_is_recorded_once(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        $url = $this->at('recurring.skip', $schedule);
        $html = $this->page($url);
        $this->assertPageSays($html, 'Skip Hosting for May 5, 2027?', '$120.00', 'Nothing posts, and the schedule goes on: its next date comes as usual.');
        $this->assertStringContainsString('<strong>A skip is final. It can&#039;t be taken back, and this date is never offered again.</strong>', $html);

        $this->followingRedirects()->post($url, ['reason' => 'Given up'])->assertOk()->assertSee('Hosting for May 5, 2027 is skipped.');
        $this->assertWritesNothing(fn () => $this->followingRedirects()->post($url, ['reason' => 'Another'])->assertOk()->assertSee('was skipped already. Nothing new was recorded.'));

        $row = ScheduleOccurrence::query()->sole();
        $this->assertSame([ScheduleOccurrence::SKIPPED, 'Given up'], [$row->answer, $row->reason]);
        // The page opened again: the date is answered.
        $this->assertPageSays($this->page($url, 409), 'Nothing was skipped. May 5, 2027 of Hosting was skipped, and a skip is final.');
    }

    public function test_a_reason_that_is_too_long_comes_back_on_its_field(): void
    {
        $schedule = $this->makeSchedule();
        $this->assertWritesNothing(function () use ($schedule): void {
            $html = $this->drawn($this->post($this->at('recurring.skip.store', $schedule), ['reason' => str_repeat('a', 501)]), 422);
            $this->assertPageSays($html, 'Nothing was skipped.', 'A reason is at most 500 characters.');
            $this->assertStringContainsString('id="sk-reason-error"', $html);
        });
    }

    public function test_an_expense_that_may_be_the_one_is_shown_beside_the_date_and_linked_once(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        $expense = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-04', 'amount_minor' => 12000, 'account_id' => $this->accountId('2010')], [['6060', 12000]]), 'the bank showed it');
        $html = $this->page(route('recurring'));
        $this->assertPageSays($html, "{$expense->label()} of May 4, 2027 is for the same vendor and the same amount. If it is this one, making it would count the cost twice.");
        $this->assertSame(["This is the one: {$expense->label()}, for Hosting, May 5, 2027 Make it: Hosting, May 5, 2027 Skip: Hosting, May 5, 2027"], $this->buttons($html));

        $url = $this->at('recurring.link', $schedule, '2027-05-05', 1, $expense);
        $html = $this->page($url);
        $this->assertSame([
            ['Name', 'Hosting', $expense->label()], ['Date', 'May 5, 2027', 'May 4, 2027'], ['Vendor', $this->vendor()->name, $this->vendor()->name], ['Amount', '$120.00', '$120.00'], ['Paid from', '2010 Credit card', '2010 Credit card'],
        ], $this->tableRows($html, 'The date due beside the expense'));

        $entries = $this->rowsWritten();
        $this->followingRedirects()->post($url)->assertOk()->assertSee("is answered by {$expense->label()}.");
        $this->assertWritesNothing(fn () => $this->followingRedirects()->post($url)->assertOk()->assertSee('Nothing new was recorded.'));
        $this->assertSame([], $this->due());
        $this->assertSame(1, ScheduleOccurrence::query()->where('answer', ScheduleOccurrence::LINKED)->count());
        $this->assertSame(array_diff_key($entries, ['schedule_occurrences' => 0, 'activity_history' => 0]), array_diff_key($this->rowsWritten(), ['schedule_occurrences' => 0, 'activity_history' => 0]), 'a link posts nothing');
        $this->assertPageSays($this->page(route('expenses.show', $expense)), 'Linked to Hosting, for May 5, 2027');
    }

    public function test_an_expense_that_does_not_fit_is_refused_on_the_list(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        $expense = $this->recordExpense($this->expenseForm(), 'another cost');

        $this->assertInstanceOf(Expense::class, $expense);
        $url = $this->at('recurring.link', $schedule, '2027-05-05', 1, $expense);
        $this->assertWritesNothing(function () use ($url, $expense): void {
            foreach ([$this->get($url), $this->post($url)] as $response) {
                $this->assertPageSays($this->drawn($response, 409), 'Nothing was linked.', "{$expense->label()} is");
            }
        });
    }

    public function test_a_date_that_is_not_open_is_answered_with_the_list_as_it_is_now(): void
    {
        $schedule = $this->makeSchedule();

        foreach (['2027-05-06' => 'May 6, 2027 is not one of the dates of Rent.', '2027-06-05' => 'June 5, 2027 of Rent is not due yet.', '2027-02-31' => 'That is not one of the schedule\'s dates.'] as $date => $words) {
            foreach (['make' => 'Nothing was made.', 'skip' => 'Nothing was skipped.'] as $what => $title) {
                $this->assertWritesNothing(function () use ($schedule, $date, $what, $title, $words): void {
                    $url = $this->at("recurring.{$what}", $schedule, $date);
                    $this->assertPageSays($this->drawn($this->get($url), 409), "{$title} {$words}");
                    $this->assertPageSays($this->drawn($this->post($url, ['action' => 'record']), 409), "{$title} {$words}", '1 date due on');
                });
            }
        }

        app(Schedules::class)->retire($schedule, 1);
        $this->assertPageSays($this->drawn($this->post($this->at('recurring.make', $schedule), ['step' => 'confirm']), 409), 'Nothing was made. Rent is retired, so nothing of it is due.');
    }

    public function test_a_page_from_before_its_draft_was_discarded_makes_nothing(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_INVOICE);
        $url = $this->at('recurring.make.store', $schedule);
        $draft = app(DueDates::class)->make($schedule, '2027-05-05', 1)->document;
        app(InvoiceDrafts::class)->discard($draft->id);

        $this->assertWritesNothing(function () use ($url): void {
            $html = $this->drawn($this->post($url), 409);
            $this->assertPageSays($html, 'Nothing was made. The page you used was open from before. Its draft for May 5, 2027 was discarded, so that date is due again. Here is the list as it is now: choose "Make it" on it if you still want the invoice.', 'Due for the second time');
            $this->assertStringContainsString($this->at('recurring.make.store', Schedule::query()->sole(), '2027-05-05', 2), $html);
        });
    }
}
