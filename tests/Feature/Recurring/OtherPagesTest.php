<?php

namespace Tests\Feature\Recurring;

use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicingSettings;
use App\Ledger\Lock;
use App\Ledger\YearClose;
use App\Models\LockChange;
use App\Models\Schedule;
use App\Recurring\DueDates;
use App\Recurring\Schedules;
use DOMXPath;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsRecurringForms;
use Tests\TestCase;

/**
 * What the other pages say of the recurring dates (mockups/books-0.12: home,
 * bills-with-link, year-close, year-close-blocked): Home's line, the line over
 * the lists of invoices, bills and expenses, and the year close's count, with a
 * draft made from a schedule named as such. Each only reads.
 */
class OtherPagesTest extends TestCase
{
    use RunsOnEngines;
    use SendsRecurringForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
    }

    /** @return list<string> Home's lines under "To do", hidden words included */
    private function toDo(): array
    {
        $items = (new DOMXPath($this->loadHtml($this->page(route('home')))))->query('//section[@aria-labelledby="home-todo"]//ul/li');

        return array_map(static fn ($li): string => trim((string) preg_replace('/\s+/u', ' ', $li->textContent)), iterator_to_array($items));
    }

    /** The recurring line over a list, or null. */
    private function over(string $route): ?string
    {
        foreach ((new DOMXPath($this->loadHtml($this->page(route($route)))))->query('//div[@class="stack-lg"]/p[@class="lock-line"]') as $line) {
            if (str_contains($line->textContent, 'recurring')) {
                return trim((string) preg_replace('/\s+/u', ' ', $line->textContent));
            }
        }

        return null;
    }

    public function test_home_says_how_many_dates_are_due_and_nothing_when_none_is(): void
    {
        $this->assertStringNotContainsStringIgnoringCase('recurring date', implode(' ', $this->toDo()));
        $rent = $this->makeSchedule(Schedule::KIND_BILL, ['first_date' => '2027-06-05']);
        $this->assertStringNotContainsStringIgnoringCase('recurring date', implode(' ', $this->toDo()), 'a schedule with nothing due');

        $draw = $this->makeSchedule(Schedule::KIND_EXPENSE);
        $lines = $this->toDo();
        $this->assertContains('1 recurring date due See it, recurring', $lines);
        $this->assertStringContainsString('href="'.route('recurring').'">See it<span class="visually-hidden">, recurring</span></a>', $this->page(route('home')));

        $this->makeSchedule(Schedule::KIND_JOURNAL, ['first_date' => '2027-04-05']);
        $this->assertContains('3 recurring dates due See them, recurring', $this->toDo());

        // After the overdue bills, and before those not due yet.
        $this->recordBill($this->billForm(['bill_date' => '2027-05-02', 'due_date' => '2027-05-05']), 'overdue');
        $this->recordBill($this->billForm(['due_date' => '2027-05-12']), 'due soon');
        $order = array_values(array_filter($this->toDo(), static fn (string $line): bool => (bool) preg_match('/^\d+ (bill|recurring)/', $line)));
        $this->assertSame(['1 bill overdue', '3 recurring dates due', '1 bill due in the'], array_map(static fn (string $line): string => (string) preg_replace('/^(\d+ (?:bill overdue|recurring dates due|bill due in the)).*/', '$1', $line), $order));

        // Answered, or its schedule retired, a date is not counted.
        app(DueDates::class)->skip($draw, '2027-05-05', 1, null);
        $this->assertContains('2 recurring dates due See them, recurring', $this->toDo());

        Gate::define('view-books', static fn (): bool => false);
        $this->assertStringNotContainsStringIgnoringCase('recurring', (string) $this->get(route('home'))->assertOk()->getContent());
        $this->assertNotNull($rent);
    }

    public function test_each_list_names_what_is_due_of_its_own_kind(): void
    {
        $lists = ['bill' => 'expenses.bills', 'expense' => 'expenses', 'invoice' => 'sales'];

        // Before the first document of its kind, and with nothing due.
        foreach ($lists as $route) {
            $this->assertNull($this->over($route));
        }

        app(InvoicingSettings::class)->change(['start_date' => '2027-05-01']);
        $this->makeSchedule(Schedule::KIND_JOURNAL);
        foreach ($lists as $route) {
            $this->assertNull($this->over($route), 'a journal entry\'s date is on none of the lists');
        }

        $this->makeSchedule();
        $this->makeSchedule(Schedule::KIND_EXPENSE, ['first_date' => '2027-04-05']);
        $this->makeSchedule(Schedule::KIND_INVOICE);
        $want = [
            'bill' => '1 recurring bill is due: Rent, May 5, 2027. See what is due',
            'expense' => '2 recurring expenses are due: Hosting, April 5, 2027; Hosting, May 5, 2027. See what is due',
            'invoice' => '1 recurring invoice is due: Monthly tuning, May 5, 2027. See what is due',
        ];
        foreach ($lists as $kind => $route) {
            $this->assertSame($want[$kind], $this->over($route), "{$kind}, before the first one");
        }

        $this->recordBill($this->billForm(), 'a bill');
        $this->recordExpense($this->expenseForm(), 'an expense');
        app(InvoiceDrafts::class)->create(['contact_id' => $this->customer()->id]);
        foreach ($lists as $kind => $route) {
            $this->assertSame($want[$kind], $this->over($route), "{$kind}, over the list");
        }

        // Four or more: three are named, and how many more.
        $this->makeSchedule(Schedule::KIND_BILL, ['name' => 'Cleaning', 'first_date' => '2027-01-05']);
        $this->assertSame('6 recurring bills are due: Cleaning, January 5, 2027; Cleaning, February 5, 2027; Cleaning, March 5, 2027; and 3 more. See what is due', $this->over('expenses.bills'));
    }

    public function test_the_year_close_says_what_is_still_due_and_closes_all_the_same(): void
    {
        $this->travelTo('2028-01-10 12:00:00');
        $page = fn (): string => $this->page(route('close.year', 2027));
        $this->assertStringNotContainsStringIgnoringCase('recurring', $this->withoutTheRail($page()));
        $draw = $this->makeSchedule(Schedule::KIND_EXPENSE, ['name' => "Owner's draw", 'first_date' => '2027-12-31', 'contact_id' => null], [['3020', null]]);
        $this->assertPageSays($page(), "1 recurring date in 2027 is still due: Owner's draw, December 31, 2027. That stops nothing. If it belongs in 2027, make it before you close; after that it is offered dated January 1, 2028.", 'Close 2027 through December 31, 2027');

        // Of the year or before it, by date, three of them named; a date of the next year is not counted.
        $rent = $this->makeSchedule(Schedule::KIND_BILL, ['first_date' => '2026-11-30', 'every' => 3, 'times' => 5]);
        $this->assertPageSays($page(), '6 recurring dates in 2027 or before it are still due: Rent, November 30, 2026; Rent, February 28, 2027; Rent, May 30, 2027; and 3 more. That stops nothing. Make those that belong in 2027 before you close; after that each is offered dated January 1, 2028.');

        app(Schedules::class)->retire($rent, 1);
        app(DueDates::class)->skip($draw, '2027-12-31', 1, null);
        $this->assertPageSays($page(), 'No recurring date up to December 31, 2027 is still due.');

        // The close goes through with one due, and keeps the four checks it always kept.
        $this->makeSchedule(Schedule::KIND_JOURNAL, ['first_date' => '2027-12-31']);
        $this->post(route('close.year.store', 2027))->assertRedirect(route('close'));
        $close = LockChange::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([LockChange::YEAR_CLOSE, ['trial_balance_balances', 'drafts_dated_in_year', 'opening_entry_exists', 'fingerprint_check_passes']], [$close->kind, array_keys($close->checklist)]);
        $this->assertPageSays($page(), 'The year 2027 is closed', '1 recurring date in 2027 is still due: Insurance used, December 31, 2027. It is offered dated January 1, 2028, the first open date: see what is due.');
    }

    /** The page without the menu, which names Recurring always. */
    private function withoutTheRail(string $html): string
    {
        return $this->loadHtml($html)->getElementsByTagName('main')->item(0)->textContent;
    }

    public function test_a_year_that_has_not_ended_counts_up_to_today(): void
    {
        $this->makeSchedule();
        $this->assertPageSays($this->page(route('close.year', 2027)), '1 recurring date in 2027 is still due: Rent, May 5, 2027.', '2027 can be closed after December 31, 2027 has passed.');
    }

    public function test_a_draft_made_from_a_schedule_stops_the_close_and_is_named_with_it(): void
    {
        $this->travelTo('2028-01-10 12:00:00');
        app(InvoicingSettings::class)->change(['start_date' => '2027-05-01']);
        $insurance = $this->makeSchedule(Schedule::KIND_JOURNAL, ['first_date' => '2027-12-31', 'memo' => 'Insurance used']);
        $tuning = $this->makeSchedule(Schedule::KIND_INVOICE, ['first_date' => '2027-12-30']);
        $dates = app(DueDates::class);
        $journal = $dates->make($insurance, '2027-12-31', 1)->document;
        $page = fn (): string => $this->page(route('close.year', 2027));
        $html = $page();
        $this->assertPageSays($html, '1 draft is dated December 31, 2027: Insurance used, 53.50, made from the schedule Insurance used. Post it or discard it, then close.', 'Open the draft', '1 recurring date in 2027 is still due: Monthly tuning');
        $this->assertStringContainsString('href="'.route('recurring.schedules.show', $insurance).'">Insurance used</a>', $html);
        $this->assertStringNotContainsString('Close 2027 through', $html);

        // An invoice's draft is counted by the same check, and is named too.
        $invoice = $dates->make($tuning, '2027-12-30', 1)->document;
        $html = $page();
        $this->assertPageSays($html, '2 drafts are dated in 2027: the invoice draft for Pinecrest Senior Living (Dec 30, 2027), 165.00, made from the schedule Monthly tuning; Insurance used (Dec 31, 2027), 53.50, made from the schedule Insurance used. Post or issue them or discard them, then close.', 'Open the journal drafts', 'Open the invoice drafts');

        $this->post(route('journal.update', $journal), ['action' => 'discard'])->assertRedirect();
        $html = $page();
        $this->assertPageSays($html, '1 draft is dated December 30, 2027: the invoice draft for Pinecrest Senior Living, 165.00, made from the schedule Monthly tuning. Issue it or discard it, then close.');
        $this->assertStringContainsString('href="'.route('sales.drafts.edit', $invoice).'">Open the draft</a>', $html);

        // One written by hand is named as it was, and one with no figures yet without any.
        app(InvoiceDrafts::class)->discard($invoice);
        $empty = app(InvoiceDrafts::class)->create(['issue_date' => '2027-12-20']);
        $this->assertPageSays($page(), '1 draft is dated December 20, 2027: an invoice draft with no customer. Issue it or discard it, then close.');
        app(InvoiceDrafts::class)->discard($empty);
        $this->assertTrue(app(YearClose::class)->checklist(2027)['drafts_dated_in_year']->passes);
        $this->assertSame('2026-12-31', app(Lock::class)->closedThrough());
    }
}
