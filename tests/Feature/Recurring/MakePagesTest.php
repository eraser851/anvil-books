<?php

namespace Tests\Feature\Recurring;

use App\Expenses\Receipts;
use App\Invoicing\InvoicingSettings;
use App\Ledger\ChartOfAccounts;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use App\Recurring\Schedules;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\SendsRecurringForms;
use Tests\TestCase;

/**
 * "Make it" through the pages (mockups/books-0.12: make-bill, make-expense,
 * invoice-draft-made, refused-no-amount): the bill's and the expense's own form
 * filled from the schedule, its question, and what is recorded; and an
 * invoice's and an entry's draft.
 */
class MakePagesTest extends TestCase
{
    use MakesReceiptFiles;
    use RunsOnEngines;
    use SendsRecurringForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
    }

    public function test_a_bill_is_made_from_the_filled_form_typed_over_once(): void
    {
        $schedule = $this->makeSchedule();
        $url = $this->at('recurring.make', $schedule);
        $this->assertPageSays($this->page($url), 'Filled from the schedule Rent, for May 5, 2027. Change anything that was different this time: the schedule stays as it is.');
        $form = $this->openForm($url);
        $this->assertSame([(string) $schedule->contact_id, '2027-05-05', '850.00', '850.00'], [$form['vendor'], $form['date'], $form['amount'], $form['lines'][1]['amount']]);

        $form['number'] = 'R-77';
        $form['amount'] = $form['lines'][1]['amount'] = '900.00';
        $question = $this->askThe($url, $form);
        $this->assertPageSays($question, 'Record this bill?', 'R-77', '$900.00');
        $this->assertStringContainsString("action=\"{$url}\"", $question);
        $this->assertSame(0, VendorBill::query()->count(), 'asking records nothing');

        $first = $this->answerThe($url, $question)->assertRedirect();
        $bill = VendorBill::query()->sole();
        $first->assertRedirect(route('expenses.bills.show', $bill));
        $this->assertSame([90000, 'R-77', '2027-05-05'], [$bill->total_minor, $bill->number, substr((string) $bill->bill_date, 0, 10)]);
        $this->assertWritesNothing(fn () => $this->assertPageSays($this->drawn($this->followingRedirects()->post($url, ['step' => 'confirm'] + $this->formFields($question))), 'This form was sent already.', 'nothing new was recorded'));

        // The schedule stays as it is, and the date is answered.
        $this->assertSame([85000, 1], [$schedule->lines()->sole()->amount_minor, $schedule->refresh()->version]);
        $this->assertSame([], $this->due());
        $this->assertPageSays($this->page(route('expenses.bills.show', $bill)), 'Made from Rent, for May 5, 2027');
        $this->assertPageSays($this->page($url, 409), "May 5, 2027 of Rent is answered already: {$bill->label()} was made for it.");
        // Asked again from the form of before: the list, and nothing made.
        $this->assertWritesNothing(fn () => $this->post($url, ['action' => 'record'] + $form)->assertStatus(409));
    }

    public function test_an_amount_the_schedule_leaves_empty_is_asked_for_once(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE, [], [['6060', null]]);
        $url = $this->at('recurring.make', $schedule);
        $form = $this->openForm($url);
        $this->assertSame(['', ''], [$form['amount'], $form['lines'][1]['amount']]);

        $this->assertWritesNothing(function () use ($url, $form): void {
            $html = $this->drawn($this->post($url, ['action' => 'record'] + $form), 422);
            $this->assertPageSays($html, "The expense wasn't recorded. Enter the amount of the expense. The schedule leaves it empty because it changes from time to time.");
            $this->assertSame(1, preg_match_all('~id="[a-z0-9-]+-error"~', $html));
            $this->assertStringContainsString('id="x-amount-error"', $html);
            // Answered all the same, by a form that never asked.
            $this->assertPageSays($this->drawn($this->post($url, ['step' => 'confirm'] + $form), 422), 'Enter the amount of the expense.');
        });

        // The whole amount is the one line's; and one line's amount is the whole.
        $question = $this->askThe($url, ['amount' => '43.10'] + $form);
        $this->assertSame('43.10', $this->formFields($question)['lines'][1]['amount']);
        $byLine = $form;
        $byLine['lines'][1]['amount'] = '44.20';
        $this->assertSame('44.20', $this->formFields($this->askThe($url, $byLine))['amount']);
        $this->answerThe($url, $question)->assertRedirect(route('expenses.show', 1));
        $this->assertSame(4310, Expense::query()->sole()->amount_minor);
    }

    public function test_lines_are_added_and_taken_away_and_totals_worked_out_with_nothing_written(): void
    {
        $schedule = $this->makeSchedule();
        $url = $this->at('recurring.make', $schedule);
        $this->assertWritesNothing(function () use ($url): void {
            $form = $this->updateForm($url, $this->openForm($url), 'add');
            $this->assertCount(2, $form['lines']);
            $form['lines'][2] = ['account' => (string) $this->accountId('6060'), 'amount' => '10.00', 'memo' => ''];
            $this->assertPageSays($this->drawn($this->post($url, ['action' => 'totals'] + $form)), 'Lines add up to $860.00: $10.00 more than the bill.');
            $refused = $this->drawn($this->post($url, ['action' => 'record'] + $form), 422);
            $this->assertPageSays($refused, "The bill wasn't recorded.");
            $this->assertStringContainsString("action=\"{$url}\"", $refused);
            $this->assertCount(1, $this->formFields($this->drawn($this->post($url, ['remove' => '2'] + $form)))['lines']);
        });
    }

    public function test_a_retired_account_is_refused_and_another_one_typed_over_it_is_recorded(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        $url = $this->at('recurring.make', $schedule);
        $form = $this->openForm($url);
        app(ChartOfAccounts::class)->retire($this->accountId('6060'));
        $this->assertWritesNothing(fn () => $this->assertPageSays($this->drawn($this->post($url, ['action' => 'record'] + $form), 422), "The expense wasn't recorded.", 'retired'));
        $form['lines'][1]['account'] = (string) $this->accountId('6040');
        $this->recordTwice($url, $form);
        $this->assertSame(1, Expense::query()->count());
    }

    public function test_receipts_chosen_with_the_answer_are_kept_and_a_wrong_file_asks_again(): void
    {
        $schedule = $this->makeSchedule();
        $url = $this->at('recurring.make', $schedule);
        $question = $this->askThe($url, $this->openForm($url));
        $this->assertWritesNothing(fn () => $this->post($url, ['step' => 'confirm', 'receipts' => [self::upload(['name' => 'note.pdf', 'bytes' => 'not one'])]] + $this->formFields($question))->assertStatus(422)->assertSee('Record this bill?'));
        $this->post($url, ['step' => 'confirm', 'receipts' => [self::upload(['name' => 'rent.pdf', 'bytes' => $this->receiptPdf()])]] + $this->formFields($question))->assertRedirect(route('expenses.bills.show', 1));
        $this->assertCount(1, Receipts::of(VendorBill::query()->sole()));
    }

    public function test_a_form_never_makes_a_copy_of_another_document(): void
    {
        $voided = $this->recordBill($this->billForm(), 'a bill');
        $this->voidBill($voided);
        $url = $this->at('recurring.make', $this->makeSchedule());
        $question = $this->askThe($url, ['copied_from' => (string) $voided->id] + $this->openForm($url));
        $this->answerThe($url, $question, ['copied_from' => (string) $voided->id])->assertRedirect();
        $this->assertNull(VendorBill::query()->latest('id')->first()?->copied_from_vendor_bill_id);
    }

    public function test_an_invoice_and_an_entry_become_drafts_made_once(): void
    {
        app(InvoicingSettings::class)->change(['start_date' => '2027-05-01']);
        $invoice = $this->makeSchedule(Schedule::KIND_INVOICE);
        $entry = $this->makeSchedule(Schedule::KIND_JOURNAL);

        foreach ([[$invoice, 'sales.drafts.edit', InvoiceDraft::class, 'Discard the draft, or void the invoice, and the date is due again.'], [$entry, 'journal.edit', JournalDraft::class, 'Once it is posted the date stays answered']] as [$schedule, $page, $model, $words]) {
            // Opening the address makes nothing.
            $this->assertWritesNothing(fn () => $this->get($this->at('recurring.make', $schedule))->assertRedirect(route('recurring')));
            $before = $model::query()->count();
            $made = $this->post($this->at('recurring.make.store', $schedule));
            $id = (int) $model::query()->max('id');
            $made->assertRedirect(route($page, $id));
            $this->assertPageSays($this->page(route($page, $id)), "Filled from the schedule {$schedule->name}, for May 5, 2027.", $words);
            $this->assertWritesNothing(fn () => $this->followingRedirects()->post($this->at('recurring.make.store', $schedule))->assertOk()->assertSee("This draft was made for {$schedule->name}, May 5, 2027, already. Nothing new was made."));
            $this->assertSame($before + 1, $model::query()->count());
        }

        $this->assertSame([], $this->due());
    }

    public function test_the_copy_of_a_voided_bill_answers_the_date_once_it_is_recorded_and_the_pages_say_so(): void
    {
        $schedule = $this->makeSchedule();
        $url = $this->at('recurring.make', $schedule);
        $this->answerThe($url, $this->askThe($url, $this->openForm($url)))->assertRedirect();
        $bill = VendorBill::query()->sole();
        $void = $this->page(route('expenses.bills.void', $bill));
        $this->assertPageSays($void, 'Made from Rent, for May 5, 2027', "{$bill->label()} answers a date of the schedule Rent.", "With \"Void {$bill->label()}\", May 5, 2027 is due again: make it once more, or skip it.", 'With "Void and copy", the copy answers that date once it is recorded; the date is due again until then.');

        $this->voidThroughThePages(route('expenses.bills.void', $bill), '2027-05-10', 'Wrong account', md5('void'), copy: true);
        $this->assertSame([['Rent', '2027-05-05', 2]], $this->due(), 'due again until the copy is recorded');
        $this->recordTwice(route('expenses.bills.store'), $this->openForm(route('expenses.bills.create', ['copy' => $bill->id])));
        $this->assertSame([], $this->due());

        $html = $this->page(route('recurring.schedules.show', $schedule));
        $rows = $this->tableRows($html, 'Each date so far');
        $this->assertStringStartsWith('Bill 1 Void since May 10, 2027, with J-', $rows[0][2]);
        $this->assertStringEndsWith('The date was due again.', $rows[0][2]);
        $this->assertSame('Bill 2 Made a second time.', $rows[1][2]);
    }

    public function test_the_void_of_a_retired_schedules_document_says_the_date_does_not_come_back(): void
    {
        $schedule = $this->makeSchedule();
        $url = $this->at('recurring.make', $schedule);
        $this->answerThe($url, $this->askThe($url, $this->openForm($url)))->assertRedirect();
        app(Schedules::class)->retire($schedule, 1);
        $html = $this->page(route('expenses.bills.void', 1));
        $this->assertPageSays($html, 'The schedule is retired, so May 5, 2027 does not come due again.');
        $this->assertStringNotContainsString('is due again', $html);
        $this->assertSame(1, ScheduleOccurrence::query()->count());
    }
}
