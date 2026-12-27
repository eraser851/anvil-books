<?php

namespace Tests\Feature\Bills;

use App\Bills\PayablesSettings;
use App\Contacts\Contacts;
use App\Expenses\Vendors;
use App\Models\Contact;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsBills;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Settings › Bills, its carried-in bills (mockups/books-0.11, BM306 to BM308),
 * a vendor's payment terms on the contact's form, and what the pages that were
 * there before say once bills have a start date, and only then.
 */
class BillSettingsPagesTest extends TestCase
{
    use ReadsBookPages;
    use RecordsBills;
    use RunsOnEngines;
    use SendsExpenseForms;

    private function read(string $url): string
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    public function test_the_start_date_is_offered_saved_changed_and_then_fixed(): void
    {
        $this->startExpenseBooks();
        $settings = app(PayablesSettings::class);
        $url = route('bills-settings.edit');
        $html = $this->read($url);
        $this->assertSame($settings->suggestedStartDate(), $this->formFields($html)['start_date']);
        $this->assertPageSays($html, 'Set the start date to begin.', 'Offered as the day your books start.');
        $this->assertNull($settings->startDate(), 'offered, not set');

        // Refusals, each at the field with what was typed.
        $before = $this->rowsWritten();

        foreach (['soon' => 'Enter the start date as a whole date, such as 2027-10-02.', '2027-02-30' => 'Enter the start date as a whole date, such as 2027-10-02.', '2025-12-31' => 'Start payables on or after it.'] as $typed => $says) {
            $response = $this->post($url, ['start_date' => (string) $typed]);
            $refused = (string) $response->assertStatus(422)->getContent();
            $this->assertStrictMarkup($refused, "start {$typed}");
            $this->assertPageSays($refused, 'The start date wasn\'t saved.', $says);
            $this->assertStringContainsString('<a href="#s-start">', $refused);
            $this->assertSame((string) $typed, $this->formFields($refused)['start_date']);
            $this->assertSame($before, $this->rowsWritten());
        }

        $this->post($url, ['start_date' => '2027-05-01'])->assertRedirect($url);
        $this->assertSame('2027-05-01', $settings->startDate());
        $saved = $this->read($url);
        $this->assertPageSays($saved, 'Saved.', 'Bills and credits from before May 1, 2027 are entered as carried-in bills');
        $this->assertStringNotContainsString('Offered as the day', $saved);
        $this->assertStringContainsString('href="'.route('bills-settings.carry-in').'"', $saved);
        // It can still change, or be taken away again.
        $this->post($url, ['start_date' => ''])->assertRedirect($url);
        $this->assertNull($settings->startDate());
        $this->assertPageSays($this->read($url), 'Set the start date to begin.');
        $this->post($url, ['start_date' => '2027-05-02'])->assertRedirect($url);
        $this->post($url, ['start_date' => '2027-05-01'])->assertRedirect($url);

        // From the first bill it is fixed: no field, and a form from before is refused.
        $this->recordBill($this->billForm(), 'the first');
        $fixed = $this->read($url);
        $this->assertPageSays($fixed, 'May 1, 2027', 'Fixed: a bill, a credit or a payment is entered, so the start date can\'t change.');
        $this->assertStringNotContainsString('id="s-start"', $fixed);
        $late = (string) $this->post($url, ['start_date' => '2027-05-02'])->assertStatus(422)->getContent();
        $this->assertStrictMarkup($late, 'fixed');
        $this->assertStringNotContainsString('href="#s-start"', $late);
        $this->assertSame('2027-05-01', $settings->startDate());
    }

    /** @param array<string, string> $fields */
    private function carryIn(array $fields, string $key = 'one'): TestResponse
    {
        return $this->post(route('bills-settings.carry-in.store'), $fields + ['key' => md5($key), 'vendor' => (string) $this->vendor()->id, 'number' => 'K-1', 'date' => '2027-04-20', 'due' => '', 'amount' => '80.00', 'memo' => '']);
    }

    public function test_bills_and_credits_are_carried_in_once_and_checked_against_payables(): void
    {
        $this->startBillBooks();
        $url = route('bills-settings.carry-in');
        $this->carryIn(['memo' => 'Strings'])->assertRedirect($url);
        $bill = VendorBill::query()->sole();
        $this->assertSame(['carried_in', 'K-1', 8000, '2027-05-20', 'Strings', md5('one')], [$bill->kind, $bill->number, $bill->total_minor, substr((string) $bill->due_date, 0, 10), $bill->memo, $bill->request_key]);
        $page = $this->read($url);
        $this->assertPageSays($page, 'Bill 1 was carried in.', '1 entered');
        $this->assertSame(['Keyline Parts Supply', '80.00', '284.95', '204.95', 'Differs'], $this->rowOf($page, 'Keyline Parts Supply'));

        // Sent twice, it is the same bill, and the page says so.
        $written = $this->rowsWritten();
        $this->carryIn(['memo' => 'Strings'])->assertRedirect($url);
        $this->assertSame($written, $this->rowsWritten());
        $this->assertPageSays($this->read($url), 'Bill 1 was carried in already, with this form. Nothing new was entered.');

        // A credit, by the other button: its number may be a bill's, and its due date is not needed.
        $this->carryIn(['kind' => 'credit', 'amount' => '20.00', 'memo' => 'Returned core'], 'a credit')->assertRedirect($url);
        $credit = VendorCredit::query()->sole();
        $this->assertSame(['carried_in', 'K-1', 2000], [$credit->kind, $credit->number, $credit->total_minor]);
        $page = $this->read($url);
        $this->assertPageSays($page, 'Vendor credit 1 was carried in.');
        $this->assertSame([['Vendor credit 1 K-1', 'Keyline Parts Supply', 'Apr 20, 2027', 'Returned core', '20.00']], $this->tableRows($page, 'Carried-in credits'));
        $this->assertSame(['Keyline Parts Supply', '60.00', '284.95', '224.95', 'Differs'], $this->rowOf($page, 'Keyline Parts Supply'));
        $this->assertStringNotContainsString('Carried-in credits: none.', $page);
    }

    /** @return list<string> */
    private function rowOf(string $html, string $vendor): array
    {
        return array_values(array_filter($this->tableRows($html, 'Carried-in bills against payables by vendor'), static fn (array $row): bool => $row[0] === $vendor))[0];
    }

    public function test_every_refusal_of_a_carried_in_bill_is_at_its_field_with_nothing_written(): void
    {
        $this->startBillBooks();
        $this->carryInABill();
        $before = $this->rowsWritten();
        $long = str_repeat('m', 501);

        foreach ([
            'no vendor' => [['vendor' => '', 'number' => ''], ['ci-vendor' => 'Choose the vendor the bill is from.'], 'bill'],
            'no vendor, a credit' => [['vendor' => '', 'number' => '', 'kind' => 'credit'], ['ci-vendor' => 'Choose the vendor the credit is from.'], 'credit'],
            'no date' => [['number' => '', 'date' => ''], ['ci-date' => null], 'bill'],
            'no such date' => [['number' => '', 'date' => '2027-04-31'], ['ci-date' => 'Enter the date as a whole date, such as 2027-10-06.'], 'bill'],
            'on the start date' => [['number' => '', 'date' => '2027-05-01'], ['ci-date' => null], 'bill'],
            'due before it' => [['number' => '', 'due' => '2027-04-19'], ['ci-due' => null], 'bill'],
            'no such due date' => [['number' => '', 'due' => 'soon'], ['ci-due' => 'Enter the due date as a whole date, such as 2027-11-05, or leave it empty.'], 'bill'],
            'no amount' => [['number' => '', 'amount' => ''], ['ci-amount' => 'Enter what is still owed on the bill.'], 'bill'],
            'no amount, a credit' => [['number' => '', 'amount' => '', 'kind' => 'credit'], ['ci-amount' => 'Enter what you can still use of the credit.'], 'credit'],
            'below zero' => [['number' => '', 'amount' => '-1.00'], ['ci-amount' => 'The amount must be above $0.00.'], 'bill'],
            'not an amount' => [['number' => '', 'amount' => 'eighty'], ['ci-amount' => null], 'bill'],
            'too large' => [['number' => '', 'amount' => '99999999999999.00'], ['ci-amount' => null], 'bill'],
            'a long number' => [['number' => str_repeat('9', 101)], ['ci-number' => null], 'bill'],
            'a long memo' => [['number' => '', 'memo' => $long], ['ci-memo' => null], 'bill'],
            'a number it used' => [[], ['ci-number' => 'Bill 1 from Keyline Parts Supply already has the number K-1. Check the number, or tick that this is another bill.'], 'bill'],
        ] as $what => [$fields, $links, $noun]) {
            $html = (string) $this->carryIn($fields, 'refused')->assertStatus(422)->getContent();
            $said = [];

            foreach ((new \DOMXPath($this->loadHtml($html)))->query('//div[contains(@class, "error-summary")]//li/a') as $link) {
                /** @var \DOMElement $link */
                $said[substr($link->getAttribute('href'), 1)] = trim($link->textContent);
            }

            $this->assertSame(array_keys($links), array_keys($said), $what);
            $this->assertRefused($this->carryIn($fields, 'refused'), array_replace($said, array_filter($links)), ["The {$noun} wasn't carried in."], array_diff_key($fields, ['kind' => true]), $what);
            $this->assertSame($before, $this->rowsWritten(), $what);
        }

        // The number, ticked for the bill that has it; for another, it is no answer.
        $this->assertPageSays((string) $this->carryIn([])->getContent(), 'This is another bill with the number K-1');
        $this->carryIn(['another' => '9'])->assertStatus(422);
        // Still ticked when something else is wrong.
        $this->assertSame('1', $this->formFields((string) $this->carryIn(['another' => '1', 'amount' => '0.00'])->assertStatus(422)->getContent())['another']);
        $this->carryIn(['another' => '1'])->assertRedirect();
        $this->assertSame(2, VendorBill::query()->count());
    }

    public function test_before_the_start_date_nothing_is_carried_in(): void
    {
        $this->startExpenseBooks();
        $before = $this->rowsWritten();
        $html = (string) $this->carryIn([])->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'no start date');
        $this->assertPageSays($html, 'Bills have no start date yet, so nothing can be recorded or carried in.');
        $this->assertSame($before, $this->rowsWritten());
    }

    public function test_a_retired_vendor_payables_still_hold_something_for_can_be_carried_in(): void
    {
        $this->startExpenseBooks();
        $gone = app(Contacts::class)->create(['name' => 'Gone Away Strings', 'is_vendor' => true]);
        $away = app(Contacts::class)->create(['name' => 'Long Gone Strings', 'is_vendor' => true]);
        $this->recordExpense(['contact_id' => $gone->id, 'expense_date' => '2027-04-20', 'amount_minor' => 3000] + $this->expenseForm([], [['2100', 3000]]), 'less owed');
        app(Contacts::class)->retire($gone);
        app(Contacts::class)->retire($away);
        app(PayablesSettings::class)->setStartDate('2027-05-01');
        $html = $this->read(route('bills-settings.carry-in'));
        $this->assertSame(['Gone Away Strings', '0.00', '−30.00', '−30.00', 'Differs'], $this->rowOf($html, 'Gone Away Strings'));
        $this->assertPageSays($html, 'Gone Away Strings (retired)');
        $this->assertStringNotContainsString('Long Gone Strings', $html, 'one retired with nothing on payables is not offered');
        $this->carryIn(['vendor' => (string) $gone->id, 'kind' => 'credit', 'amount' => '30.00'])->assertRedirect();
        $this->assertSame(['Gone Away Strings', '−30.00', '−30.00', '0.00', 'Matches'], $this->rowOf($this->read(route('bills-settings.carry-in')), 'Gone Away Strings'));
    }

    public function test_a_vendors_terms_are_on_its_contact_form_once_bills_have_a_start_date(): void
    {
        $this->startExpenseBooks();
        $vendor = $this->vendor();
        $url = route('contacts.show', $vendor);
        $this->assertStringNotContainsString('ct-terms', $this->read($url));
        app(PayablesSettings::class)->setStartDate('2027-05-01');
        $html = $this->read($url);
        $this->assertPageSays($html, 'Payment terms, in days', '0 is due on receipt');
        $form = $this->formFields($html, route('contacts.update', $vendor));
        $this->assertSame('', $form['vendor_terms']);

        foreach (['14' => 14, ' 30 ' => 30, '0' => 0, '' => null, '365' => 365] as $typed => $days) {
            $this->post(route('contacts.update', $vendor), ['vendor_terms' => (string) $typed] + $form)->assertRedirect($url);
            $this->assertSame($days, $vendor->refresh()->vendor_terms_days);
            $this->assertSame((string) $days, $this->formFields($this->read($url), route('contacts.update', $vendor))['vendor_terms']);
        }

        // Refused at the field, with all that is wrong said at once and nothing of the form saved.
        foreach (['366', '-1', 'thirty', '1.5', '99999999999999999999'] as $typed) {
            $response = $this->post(route('contacts.update', $vendor), ['vendor_terms' => $typed, 'note' => 'Not saved'] + $form);
            $this->assertRefused($response, ['ct-terms' => 'Payment terms are a whole number of days from 0 (due on receipt) to 365.'], [], ['vendor_terms' => $typed], $typed);
        }

        $response = $this->post(route('contacts.update', $vendor), ['vendor_terms' => '366', 'name' => ''] + $form)->assertStatus(422);
        $this->assertStringContainsString('<a href="#ct-name">', (string) $response->getContent());
        $this->assertStringContainsString('<a href="#ct-terms">', (string) $response->getContent());
        $this->assertSame([365, null], [$vendor->refresh()->vendor_terms_days, $vendor->note]);

        // A new vendor has them from its first save; a form without the field leaves them alone.
        $new = $this->formFields($this->read(route('contacts.create', ['vendor' => 1])));
        $this->assertArrayHasKey('vendor_terms', $new);
        $this->post(route('contacts.store'), ['name' => 'Tin Roof Signs', 'vendor_terms' => '21'] + $new)->assertRedirect();
        $added = Contact::query()->where('name', 'Tin Roof Signs')->sole();
        $this->assertSame(21, $added->vendor_terms_days);
        $this->post(route('contacts.store'), ['name' => 'Never Added', 'vendor_terms' => '999'] + $new)->assertStatus(422);
        $this->assertFalse(Contact::query()->where('name', 'Never Added')->exists());
        $this->post(route('contacts.update', $added), array_diff_key($new, ['vendor_terms' => true]) + ['name' => 'Tin Roof Signs'])->assertStatus(422);
        $this->post(route('contacts.update', $added), ['name' => 'Tin Roof Signage'] + array_diff_key($new, ['vendor_terms' => true]))->assertRedirect();
        $this->assertSame(['Tin Roof Signage', 21], [$added->refresh()->name, $added->vendor_terms_days]);
        // The new bill's form uses them.
        $this->assertSame('2027-05-31', $this->formFields($this->read(route('expenses.bills.create', ['vendor' => $added->id])))['due']);

        // One that is a customer alone is not asked.
        $customer = app(Contacts::class)->create(['name' => 'A Customer', 'is_customer' => true]);
        $this->assertStringNotContainsString('ct-terms', $this->read(route('contacts.show', $customer)));
    }

    public function test_the_pages_that_were_there_before_say_what_bills_change_only_once_they_have_a_start_date(): void
    {
        $this->startExpenseBooks();
        $before = $this->read(route('expenses'));
        $this->assertPageSays($before, 'when you pay it, put a line of the expense on 2100 and name the vendor.');
        $this->assertPageSays($this->read(route('expenses.create')), 'an owner\'s draw, a bill on payables) is allowed');
        app(PayablesSettings::class)->setStartDate('2027-05-01');
        $after = $this->read(route('expenses'));
        $this->assertPageSays($after, 'A bill still unpaid from then is a bill, carried in under Settings, Bills.');
        $this->assertStringNotContainsString('put a line of the expense on', $after);
        $form = $this->read(route('expenses.create'));
        $this->assertPageSays($form, 'an owner\'s draw) is allowed', 'Something to pay later is a bill.');
        $this->recordExpense($this->expenseForm(), 'one');
        $this->assertPageSays($this->read(route('expenses')), 'newest first: expenses, payments of bills, vendor refunds (a minus) and sales tax payments.');

        // Settings lists the page, under its own part of the rail, for whoever records expenses.
        $settings = $this->read(route('bills-settings.edit'));
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('bills-settings.edit'), '~').'"[^>]*aria-current="page"[^>]*>\s*Bills~', $settings);
        $this->assertSame(30, app(Vendors::class)->setTerms($this->vendor(), 30)->vendor_terms_days);
    }
}
