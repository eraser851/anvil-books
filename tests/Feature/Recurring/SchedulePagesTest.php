<?php

namespace Tests\Feature\Recurring;

use App\Expenses\ExpenseVoids;
use App\Expenses\Vendors;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\SalesTaxRates;
use App\Journal\JournalDrafts;
use App\Ledger\Reversal;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueDates;
use App\Recurring\Schedules;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsRecurringForms;
use Tests\TestCase;

/**
 * The schedules' own pages (mockups/books-0.12: schedules, schedule-bill,
 * schedule-expense, schedule-invoice, schedule-journal, schedule-draw,
 * schedule-change, schedule-retire, schedule-rent, schedule-reversed,
 * schedule-retired, repeat-this).
 */
class SchedulePagesTest extends TestCase
{
    use RunsOnEngines;
    use SendsRecurringForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
    }

    private function newOne(string $kind): string
    {
        return route('recurring.schedules.create', $kind);
    }

    public function test_the_list_shows_every_schedule_by_name_and_the_retired_ones_when_asked(): void
    {
        $this->makeSchedule();
        $this->makeSchedule(Schedule::KIND_JOURNAL, ['times' => 12]);
        $this->makeSchedule(Schedule::KIND_EXPENSE, ['every' => 2, 'unit' => 'week', 'name' => 'Draw', 'contact_id' => null], [['3020', null]]);
        $this->makeSchedule(Schedule::KIND_INVOICE, ['last_date' => '2027-05-06']);
        app(Schedules::class)->retire($this->makeSchedule(Schedule::KIND_EXPENSE), 1);
        $html = $this->page(route('recurring.schedules'));

        $this->assertPageSays($html, 'Retired schedules hidden', '4 schedules', 'Due (4)');
        $this->assertSame([
            ['Draw', 'Expense', '', 'Every 2 weeks', 'May 19, 2027', 'Asked for'],
            ['Insurance used', 'Journal entry', '', 'Every month, 12 times', 'Jun 5, 2027', '53.50'],
            ['Monthly tuning', 'Invoice', 'Pinecrest Senior Living', 'Every month, until May 6, 2027', 'No more dates', '165.00'],
            ['Rent', 'Bill', 'Cedar Lane Properties', 'Every month', 'Jun 5, 2027', '850.00'],
        ], $this->tableRows($html, 'Every schedule, by name'));

        $all = $this->page(route('recurring.schedules', ['retired' => 1, 'kind' => 'expense']));
        $this->assertPageSays($all, 'Retired schedules shown', '2 schedules');
        $this->assertSame(['Hosting', 'Expense', $this->vendor()->name, 'Every month', 'Retired May 10, 2027', '120.00'], $this->tableRows($all, 'Every schedule, by name')[1]);
        app(Schedules::class)->retire(Schedule::query()->where('kind', 'bill')->sole(), 1);
        $this->assertPageSays($this->page(route('recurring.schedules', ['kind' => 'bill'])), 'No schedule matches.');
    }

    public function test_a_bill_schedule_is_set_up_from_its_form_and_sent_twice_is_one(): void
    {
        $url = $this->newOne('bill');
        $form = $this->openForm($url);
        $this->assertSame(['1', 'month', '2027-05-10'], [$form['every'], $form['unit'], $form['first_date']]);
        $form = ['name' => 'Rent', 'first_date' => '2027-01-31', 'times' => '12', 'vendor' => (string) $this->vendor('Cedar Lane Properties')->id, 'amount' => '850.00', 'memo' => 'Workshop rent'] + $form;
        $form['lines'][1] = ['account' => (string) $this->accountId('6010'), 'amount' => '850.00', 'memo' => ''];

        $this->assertWritesNothing(function () use ($url, $form): void {
            $html = $this->drawn($this->post($url, ['action' => 'dates'] + $form));
            $this->assertPageSays($html, 'The first dates: January 31, 2027; February 28, 2027; March 31, 2027; April 30, 2027. The last of 12: December 31, 2027. A shorter month takes its last day.', 'Lines add up to $850.00: nothing left to place.');
        });

        $this->followingRedirects()->post($url, ['action' => 'save'] + $form)->assertOk()->assertSee('Rent is set up.');
        $this->assertWritesNothing(fn () => $this->followingRedirects()->post($url, ['action' => 'save'] + $form)->assertOk()->assertSee('This form was sent already: Rent is set up once.'));

        $schedule = Schedule::query()->sole();
        $this->assertSame(['bill', 'Rent', 1, 'month', 12, 'Workshop rent', 85000], [$schedule->kind, $schedule->name, $schedule->every, $schedule->unit, $schedule->times, $schedule->memo, $schedule->lines()->sole()->amount_minor]);
        $this->assertPageSays($this->page(route('recurring.schedules.show', $schedule)), 'Every month from January 31, 2027, 12 times', 'May 10, 2027: set up by');
    }

    public function test_each_other_kind_is_set_up_from_its_form(): void
    {
        $expense = ['name' => "Owner's draw", 'every' => '2', 'unit' => 'week', 'account' => (string) $this->accountId('1010'), 'method' => 'check'] + $this->openForm($this->newOne('expense'));
        $expense['lines'][1]['account'] = (string) $this->accountId('3020');
        $this->post($this->newOne('expense'), ['action' => 'save'] + $expense)->assertRedirect(route('recurring.schedules.show', 1));
        $this->assertNull(Schedule::query()->findOrFail(1)->lines()->sole()->amount_minor, 'left empty: it is asked for each time');
        $this->assertPageSays($this->page(route('recurring.schedules.show', 1)), 'Every 2 weeks', 'Asked for', 'Check');

        // An item just chosen fills its line; its price may then be typed over.
        $invoice = ['name' => 'Tuning', 'customer' => (string) $this->customer()->id] + $this->openForm($this->newOne('invoice'));
        $invoice['lines'][1]['item'] = (string) $this->tuning->id;
        $filled = $this->updateForm($this->newOne('invoice'), $invoice, 'totals');
        $this->assertSame(['Piano tuning', '1', '165.00', (string) $this->accountId('4010')], [$filled['lines'][1]['description'], $filled['lines'][1]['quantity'], $filled['lines'][1]['unit_price'], $filled['lines'][1]['account']]);
        $html = $this->drawn($this->post($this->newOne('invoice'), ['action' => 'totals'] + $filled));
        $this->assertPageSays($html, 'Sales tax: none, no line is taxable', 'Total 165.00');
        $this->post($this->newOne('invoice'), ['action' => 'save'] + $filled)->assertRedirect(route('recurring.schedules.show', 2));
        $this->assertPageSays($this->page(route('recurring.schedules.show', 2)), 'Total before sales tax', '165.00', 'Customer Pinecrest Senior Living');

        $entry = ['name' => 'Insurance used', 'times' => '12', 'memo' => 'Insurance used'] + $this->openForm($this->newOne('journal'));
        $entry['lines'][1] = ['account' => (string) $this->accountId('6020'), 'debit' => '53.50'] + $entry['lines'][1];
        $entry['lines'][2] = ['account' => (string) $this->accountId('1300'), 'credit' => '53.50'] + $entry['lines'][2];
        $this->assertPageSays($this->drawn($this->post($this->newOne('journal'), ['action' => 'totals'] + $entry)), 'Balanced: debits equal credits.', '12 times $53.50 is $642.00 in all.', 'The date due');
        $this->post($this->newOne('journal'), ['action' => 'save'] + $entry)->assertRedirect(route('recurring.schedules.show', 3));
        $this->assertSame([5350, -5350], Schedule::query()->findOrFail(3)->lines()->orderBy('line_no')->pluck('amount_minor')->all());
    }

    public function test_each_line_is_added_and_taken_away_on_every_kind(): void
    {
        $this->assertWritesNothing(function (): void {
            foreach (Schedule::KINDS as $kind) {
                $url = $this->newOne($kind);
                $form = $this->openForm($url);
                $lines = count($form['lines']);
                $more = $this->updateForm($url, $form, 'add');
                $this->assertCount($lines + 1, $more['lines'], $kind);
                $this->assertCount($lines, $this->formFields($this->drawn($this->post($url, ['remove' => '1'] + $more)))['lines'], $kind);
            }
        });
    }

    public function test_what_is_wrong_is_said_on_its_field_and_nothing_is_saved(): void
    {
        $vendor = (string) $this->vendor()->id;
        $line = ['account' => (string) $this->accountId('6010'), 'amount' => '10.00', 'memo' => ''];
        $good = ['name' => 'Rent', 'every' => '1', 'unit' => 'month', 'first_date' => '2027-05-05', 'last_date' => '', 'times' => '', 'vendor' => $vendor, 'amount' => '10.00', 'memo' => '', 'lines' => [1 => $line]];
        $wrong = [
            's-name' => [['name' => ''], 'Give the schedule a name.'],
            's-name ' => [['name' => str_repeat('a', 121)], "A schedule's name is at most 120 characters."],
            's-every' => [['every' => '0'], 'Every'],
            's-first' => [['first_date' => ''], 'Give the first date.'],
            's-first ' => [['first_date' => 'soon'], 'Enter the first date as a whole date'],
            's-last' => [['last_date' => 'later'], 'Enter the last date as a whole date'],
            's-last ' => [['last_date' => '2027-05-01'], 'last date'],
            's-times' => [['times' => 'x'], 'times'],
            's-times ' => [['times' => '3', 'last_date' => '2028-05-05'], 'not both'],
            'b-vendor' => [['vendor' => ''], 'vendor'],
            'b-amount' => [['amount' => 'ten'], "can't be read as an amount"],
            'b-amount ' => [['amount' => '11.00'], '$11.00'],
            'l1-account' => [['lines' => [1 => ['account' => ''] + $line]], 'account'],
            'l1-amount' => [['lines' => [1 => ['amount' => 'x'] + $line]], "can't be read as an amount"],
        ];

        foreach ($wrong as $field => [$typed, $words]) {
            $this->assertWritesNothing(function () use ($field, $typed, $words, $good): void {
                $html = $this->drawn($this->post($this->newOne('bill'), ['action' => 'save'] + $typed + $good), 422);
                $this->assertPageSays($html, "The schedule wasn't saved.", $words);
                $this->assertStringContainsString('id="'.trim($field).'-error"', $html, "{$field}: ".json_encode($typed));
            });
        }

        // An invoice's and an entry's own.
        $at = ['every' => '1', 'unit' => 'month', 'first_date' => '2027-05-05', 'name' => 'One'];
        $this->assertWritesNothing(function () use ($at): void {
            $html = $this->drawn($this->post($this->newOne('invoice'), ['action' => 'save', 'lines' => [1 => ['description' => '', 'quantity' => '1', 'unit_price' => '5.00', 'account' => (string) $this->accountId('4010')]]] + $at), 422);
            $this->assertStringContainsString('id="d-customer-error"', $html);
            $this->assertStringContainsString('id="d1-desc-error"', $html);
            $this->assertPageSays($html, 'Choose the customer.', 'Give a description.');
            $html = $this->drawn($this->post($this->newOne('invoice'), ['action' => 'save', 'customer' => (string) $this->customer()->id] + $at), 422);
            $this->assertStringContainsString('id="d1-desc-error"', $html);
            $html = $this->drawn($this->post($this->newOne('journal'), ['action' => 'save', 'lines' => [1 => ['account' => (string) $this->accountId('6020'), 'debit' => '5.00'], 2 => ['account' => (string) $this->accountId('1300'), 'credit' => '4.00']]] + $at), 422);
            $this->assertPageSays($html, "The schedule wasn't saved.", 'Out of balance by $1.00');
        });
    }

    public function test_choosing_a_vendor_fills_the_account_kept_for_it(): void
    {
        app(Vendors::class)->setDefaultAccount($this->vendor(), $this->accountId('6060'));
        $form = $this->updateForm($this->newOne('expense'), ['vendor' => (string) $this->vendor()->id] + $this->openForm($this->newOne('expense')), 'totals');
        $this->assertSame((string) $this->accountId('6060'), $form['lines'][1]['account']);
    }

    public function test_a_document_is_repeated_from_its_page(): void
    {
        $bill = $this->recordBill($this->billForm(['memo' => 'Strings'], [['5010', 3000, 'bass'], ['6040', 2000]]), 'a bill');
        $expense = $this->recordExpense($this->expenseForm(), 'an expense');
        app(InvoicingSettings::class)->change(['start_date' => '2027-05-01']);
        $draft = app(InvoiceDrafts::class)->create(['contact_id' => $this->customer()->id, 'lines' => [['item_id' => $this->tuning->id, 'quantity' => '2']]]);
        $invoice = app(Invoices::class)->issue($draft->id);

        foreach ([['bill', $bill->id, route('expenses.bills.show', $bill), $bill->label()], ['expense', $expense->id, route('expenses.show', $expense), $expense->label()], ['invoice', $invoice->id, route('sales.invoice', $invoice), $invoice->number]] as [$kind, $id, $page, $label]) {
            $url = route('recurring.schedules.create', ['kind' => $kind, 'from' => $id]);
            $this->assertStringContainsString('href="'.e($url).'">Repeat this</a>', $this->page($page));
            $html = $this->page($url);
            $this->assertPageSays($html, "Filled from {$label}.", 'and from when, and check what is filled in.');
            $form = $this->formFields($html);
            $this->assertSame(['', (string) $id], [$form['name'], $form['from']]);
            // Named and saved as it is filled in.
            $this->post($this->newOne($kind), ['name' => "Again {$kind}", 'action' => 'save'] + $form)->assertRedirect();
        }

        $of = static fn (string $kind): Schedule => Schedule::query()->where('kind', $kind)->sole();
        $this->assertSame([[$this->accountId('5010'), 3000, 'bass'], [$this->accountId('6040'), 2000, null]], $of('bill')->lines()->orderBy('line_no')->get()->map(static fn ($line): array => [$line->account_id, $line->amount_minor, $line->memo])->all());
        $this->assertSame([$expense->contact_id, $expense->account_id, $expense->method, $expense->amount_minor], [$of('expense')->contact_id, $of('expense')->account_id, $of('expense')->method, (int) $of('expense')->lines()->sum('amount_minor')]);
        $this->assertSame([$this->tuning->id, 'Piano tuning', 16500], [$of('invoice')->lines()->sole()->item_id, $of('invoice')->lines()->sole()->description, $of('invoice')->lines()->sole()->unit_price_minor]);

        // A void one is not repeated, and one that is not there is not found.
        $this->voidBill($bill);
        $this->assertStringNotContainsString('Repeat this', $this->page(route('expenses.bills.show', $bill)));
        $this->get(route('recurring.schedules.create', ['kind' => 'bill', 'from' => $bill->id]))->assertNotFound();
        $this->get(route('recurring.schedules.create', ['kind' => 'bill', 'from' => 99]))->assertNotFound();
        $carriedIn = $this->carryInABill();
        $this->assertStringNotContainsString('Repeat this', $this->page(route('expenses.bills.show', $carriedIn)));
        $this->get(route('recurring.schedules.create', ['kind' => 'bill', 'from' => $carriedIn->id]))->assertNotFound();
    }

    public function test_a_change_reaches_every_date_not_answered_yet_and_is_kept_in_words(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_BILL, ['first_date' => '2027-04-05'], [['6010', null]]);
        $url = route('recurring.schedules.edit', $schedule);
        $this->assertPageSays($this->page($url), 'A change reaches every date not answered yet. Two are already due: April 5, 2027 and May 5, 2027. They will be filled in as you save it here, and so will every date after them.', 'Dates not answered yet: April 5, 2027; May 5, 2027; June 5, 2027; July 5, 2027.');
        $form = $this->openForm($url);
        $this->assertSame(['', '1'], [$form['amount'], $form['version']]);

        $this->assertWritesNothing(fn () => $this->followingRedirects()->post($url, ['action' => 'save'] + $form)->assertOk()->assertSee('Nothing was different, so Rent was not changed.'));

        $form['amount'] = $form['lines'][1]['amount'] = '875.00';
        $this->followingRedirects()->post($url, ['action' => 'save', 'name' => 'Workshop rent'] + $form)->assertOk()->assertSee('Workshop rent is changed.');
        $this->assertSame([2, 'Workshop rent', 87500], [$schedule->refresh()->version, $schedule->name, $schedule->lines()->sole()->amount_minor]);
        $this->assertPageSays($this->page(route('recurring.schedules.show', $schedule)), 'The name, until then "Rent", is "Workshop rent". The amount, until then asked for each time, is $875.00.', 'Due now: April 5, 2027; May 5, 2027.');
        $this->assertSame('875.00', $this->tableRows($this->page(route('recurring')), 'What is due on')[0][2]);

        // The form of before, sent again: nothing is saved and it is drawn as it is now.
        $this->assertWritesNothing(function () use ($url, $form): void {
            $html = $this->drawn($this->post($url, ['action' => 'save', 'name' => 'Mine'] + $form), 409);
            $this->assertPageSays($html, 'This schedule was changed in another tab or window. Nothing you sent was saved.');
            $this->assertSame(['Workshop rent', '2'], [$this->formFields($html)['name'], $this->formFields($html)['version']]);
        });
    }

    public function test_a_change_that_leaves_an_answered_date_out_is_refused_on_the_first_date(): void
    {
        $schedule = $this->makeSchedule();
        app(DueDates::class)->skip($schedule, '2027-05-05', 1);
        $url = route('recurring.schedules.edit', $schedule);
        $this->assertWritesNothing(function () use ($url): void {
            $html = $this->drawn($this->post($url, ['action' => 'save', 'first_date' => '2027-05-01'] + $this->openForm($url)), 422);
            $this->assertPageSays($html, "The change wasn't saved.", 'May 5, 2027');
            $this->assertStringContainsString('id="s-first-error"', $html);
        });
    }

    public function test_retiring_names_the_dates_still_due_and_is_done_once(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_BILL, ['first_date' => '2027-04-05']);
        $url = route('recurring.schedules.retire', $schedule);
        $html = $this->page($url);
        $this->assertPageSays($html, 'Retire Rent?', 'Dates due now April 5, 2027; May 5, 2027', 'The dates due now are dropped from what is due, with no answer.', 'No more dates of it come due.');
        $form = $this->formFields($html);

        // Changed since: asked again, with the version of now.
        $this->assertWritesNothing(fn () => $this->assertPageSays($this->drawn($this->post($url, ['version' => '9']), 409), 'Rent was changed since you opened this page. Here it is as it is now.'));
        $this->followingRedirects()->post($url, $form)->assertOk()->assertSee('Rent is retired. Nothing more of it comes due.');
        $this->assertWritesNothing(fn () => $this->followingRedirects()->post($url, $form)->assertOk()->assertSee('Rent was retired already. Nothing changed.'));
        $this->assertSame([], $this->due());

        // Its page stays, without its next dates or a way back; its forms lead there.
        $html = $this->page(route('recurring.schedules.show', $schedule));
        $this->assertPageSays($html, 'Retired May 10, 2027', 'Past dates', 'May 10, 2027: retired by');
        foreach (['Next dates', 'Changing, retiring', 'back in use'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertWritesNothing(function () use ($url, $schedule): void {
            foreach ([$this->get($url), $this->get(route('recurring.schedules.edit', $schedule)), $this->post(route('recurring.schedules.update', $schedule), ['action' => 'save'])] as $response) {
                $response->assertRedirect(route('recurring.schedules.show', $schedule))->assertSessionHas('schedule.words', 'Rent is retired, so it does not change. Make a new schedule instead.');
            }
        });
    }

    public function test_the_past_dates_say_what_became_of_each_answer(): void
    {
        $dates = app(DueDates::class);
        $hosting = $this->makeSchedule(Schedule::KIND_EXPENSE, ['every' => 1, 'unit' => 'week', 'first_date' => '2027-04-26']);
        $made = $dates->make($hosting, '2027-04-26', 1, ['expense_date' => '2027-04-28'])->document;
        app(ExpenseVoids::class)->voidExpense($made, '2027-05-10', 'Wrong card', md5('void'));
        $dates->make($hosting, '2027-04-26', 2);
        $dates->skip($hosting, '2027-05-03', 1, 'Not charged');
        $dates->skip($hosting, '2027-05-10', 1);
        $rows = $this->tableRows($this->page(route('recurring.schedules.show', $hosting)), 'Each date so far');
        $this->assertMatchesRegularExpression('/^Expense 1 Void since May 10, 2027, with J-\d+\. The date was due again\. Dated April 28, 2027\.$/', $rows[0][2]);
        $this->assertSame(['Apr 26, 2027', 'Made', 'Expense 2 Made a second time.', 'May 10, 2027', '120.00'], $rows[1]);
        $this->assertSame(['May 3, 2027', 'Skipped', 'Reason: Not charged', 'May 10, 2027', ''], $rows[2]);
        $this->assertSame('No reason given', $rows[3][2]);

        $used = $this->makeSchedule(Schedule::KIND_JOURNAL);
        $draft = $dates->make($used, '2027-05-05', 1)->document;
        $this->assertSame('Journal draft '.$draft->id, $this->tableRows($this->page(route('recurring.schedules.show', $used)), 'Each date so far')[0][2]);
        $entry = app(JournalDrafts::class)->post($draft->id);
        $this->assertPageSays($this->page(route('journal.entry', $entry)), 'Made from Insurance used, for May 5, 2027');
        app(Reversal::class)->reverse($entry, '2027-05-10');
        $row = $this->tableRows($this->page(route('recurring.schedules.show', $used)), 'Each date so far')[0];
        $this->assertStringContainsString('on May 10, 2027. The date stays answered. If the cost still belongs here, post a new journal entry.', $row[2]);
        $this->assertSame('53.50', $row[4]);

        app(InvoicingSettings::class)->change(['start_date' => '2027-05-01']);
        $tuning = $this->makeSchedule(Schedule::KIND_INVOICE);
        app(InvoiceDrafts::class)->discard($dates->make($tuning, '2027-05-05', 1)->document->id);
        $draft = $dates->make($tuning, '2027-05-05', 2)->document;
        $rows = $this->tableRows($this->page(route('recurring.schedules.show', $tuning)), 'Each date so far');
        $this->assertStringEndsWith('Discarded. The date was due again.', $rows[0][2]);
        $this->assertSame('165.00', $rows[1][4]);
        $invoice = app(Invoices::class)->issue($draft->id);
        $this->assertPageSays($this->page(route('sales.invoice', $invoice)), 'Made from Monthly tuning, for May 5, 2027');
        $this->assertPageSays($this->page(route('sales.invoice.void', $invoice)), "{$invoice->number} answers a date of the schedule Monthly tuning.", 'With "Void", May 5, 2027 is due again', 'the draft answers that date.');
        $this->assertSame(2, ScheduleOccurrence::query()->where('schedule_id', $tuning->id)->count());
    }

    public function test_a_taxable_line_says_that_the_tax_is_worked_out_on_the_draft(): void
    {
        app(SalesTaxRates::class)->add(['name' => 'Sales tax', 'rate_millionths' => 75000, 'starts_on' => '2027-01-01']);
        $form = ['customer' => (string) $this->customer()->id, 'lines' => [1 => ['description' => 'Bench', 'quantity' => '1', 'unit_price' => '100.00', 'account' => (string) $this->accountId('4010'), 'taxable' => '1']]] + $this->openForm($this->newOne('invoice'));
        $this->assertPageSays($this->drawn($this->post($this->newOne('invoice'), ['action' => 'totals'] + $form)), 'Subtotal 100.00', "Sales tax: at the rate in force on each invoice's date", 'Worked out on the draft');
    }
}
