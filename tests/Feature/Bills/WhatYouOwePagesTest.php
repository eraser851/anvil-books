<?php

namespace Tests\Feature\Bills;

use App\Bills\BillsHome;
use App\Bills\CarriedInCheck;
use App\Bills\OpenBillNotices;
use App\Bills\Payables;
use App\Bills\PayablesSettings;
use App\Http\Controllers\Bills\WhatYouOweController;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\PayablesSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\Support\SendsBillForms;
use Tests\TestCase;

/**
 * "What you owe" where the fixture's books never are: empty, apart from the
 * ledger, over more than one page and read by someone who only reads; and the
 * pages of other parts that keep payables to bills once a start date is set.
 */
class WhatYouOwePagesTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;
    use SendsBillForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    private function read(string $url, int $status = 200): string
    {
        $html = (string) $this->get($url)->assertStatus($status)->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    private function carryInTheRest(): void
    {
        foreach (app(CarriedInCheck::class)->byVendor() as $contact => $row) {
            $row['difference'] === 0 ?: $this->carryInABill(['contact_id' => $contact, 'number' => null, 'total_minor' => $row['difference']], "rest {$contact}");
        }
    }

    public function test_each_reason_the_total_differs_from_payables_is_said_and_led_from(): void
    {
        $url = route('expenses.owed');
        $carried = $this->read($url);
        $this->assertPageSays($carried, 'Carried-in bills don\'t match payables.', 'They differ for');
        $this->assertStringContainsString('href="'.route('bills-settings.carry-in').'"', $carried);

        $before = $this->read(route('expenses.owed', ['date' => '2027-04-30']));
        $this->assertPageSays($before, 'This is before bills began, on May 1, 2027.', 'For a day before the start date the ledger alone is the record');

        $this->carryInTheRest();
        $this->assertPageSays($this->read($url), 'equals 2100 Accounts payable on May 10, 2027.');

        $bill = $this->recordBill($this->billForm(), 'bill');
        DB::table('vendor_bills')->where('id', $bill->id)->update(['total_minor' => 5100]);
        $apart = $this->read($url);
        $this->assertPageSays($apart, 'The total doesn\'t equal 2100 Accounts payable.', 'They differ for Keyline Parts Supply (1.00).', 'php artisan anvil:documents:check');
        $this->assertStringContainsString('<div class="notice danger" role="alert">', $apart);
    }

    public function test_the_open_bills_come_in_pages_with_one_total(): void
    {
        $this->carryInTheRest();
        $before = count(app(Payables::class)->owedOn('2027-05-10')->bills);

        for ($n = $before; $n < WhatYouOweController::BILLS_PER_PAGE + 1; $n++) {
            $this->recordBill($this->billForm(['due_date' => '2027-06-30', 'total_minor' => 100]), "bill {$n}");
        }

        [$first, $second] = [$this->read(route('expenses.owed')), $this->read(route('expenses.owed', ['page' => 2]))];
        $caption = 'Each open bill and its age on May 10, 2027';
        $this->assertCount(WhatYouOweController::BILLS_PER_PAGE, $this->tableRows($first, $caption));
        $this->assertCount(1, $this->tableRows($second, $caption));
        $this->assertSame($this->tableRows($first, $caption, 'tfoot'), $this->tableRows($second, $caption, 'tfoot'), 'the total is of every page');
        $this->assertPageSays($first, 'Open bills 1 to 50 of 51.', 'Later due');
        $this->assertPageSays($second, 'Open bills 51 to 51 of 51.', 'Earlier due');

        foreach (['0', '-1', 'x', '99'] as $asked) {
            $this->read(route('expenses.owed', ['page' => $asked]));
        }
    }

    public function test_a_reader_reads_it_and_is_offered_nothing_to_record(): void
    {
        $this->carryInTheRest();
        $this->recordBill($this->billForm(), 'bill');
        $reader = User::query()->forceCreate(['id' => 2, 'name' => 'A reader', 'email' => 'reader@example.test', 'password' => 'not-a-real-hash']);
        Gate::before(static fn (User $user, string $gate): ?bool => $user->id === 2 && $gate === 'view-books' ? true : null);
        $this->actingAs($reader);
        $this->assertStringNotContainsString('Record bill payments', $this->read(route('expenses.owed')));
        $vendor = $this->read(route('expenses.vendors.show', $this->vendor()));

        foreach (['New bill', 'Record a payment', 'Record a vendor credit', 'New expense'] as $offer) {
            $this->assertStringNotContainsString(">{$offer}<", $vendor);
        }

        $this->assertStringNotContainsString('New bill', $this->read(route('home')));
        auth()->logout();
        $this->get(route('expenses.owed'))->assertRedirect(route('login'));
    }

    public function test_payables_are_no_longer_offered_for_a_line_and_are_refused_at_the_line_that_names_them(): void
    {
        $payables = $this->accountId('2100');
        $settings = app(PayablesSettings::class);
        $this->assertTrue($settings->keeps(LedgerAccount::query()->findOrFail($payables)));
        $this->assertFalse($settings->keeps(LedgerAccount::query()->findOrFail($this->accountId('5010'))));
        $option = '2100 Accounts payable</option>';

        foreach (['expenses.create' => 'expenses.store', 'expenses.refunds.create' => 'expenses.refunds.store'] as $form => $store) {
            $page = $this->read(route($form));
            $this->assertStringNotContainsString($option, $page, $form);
            $sent = ['vendor' => (string) $this->vendor()->id, 'vendor_shown' => (string) $this->vendor()->id, 'amount' => '50.00', 'account' => (string) $this->accountId('1010'), 'method' => 'other', 'lines' => [1 => ['account' => (string) $payables, 'amount' => '50.00', 'memo' => '']]] + $this->formFields($page);
            // The ledger's own check refuses it as it is posted (PayablesOnlyThroughBills), so at the question's answer.
            $refused = (string) $this->answerThe(route($store), $this->askThe(route($store), $sent))->assertStatus(422)->getContent();
            $this->assertStrictMarkup($refused, $store);
            $this->assertPageSays($refused, '2100 Accounts payable moves only through bills. Choose another account.');
            $this->assertStringContainsString('href="#l1-account"', $refused);
        }

        $this->assertSame(0, Expense::query()->where('contact_id', $this->vendor()->id)->where('expense_date', '2027-05-10')->count());

        // Not a default account either, and a default from before is not filled in.
        $this->assertStringNotContainsString($option, $this->read(route('contacts.show', $this->vendor())));
        Contact::query()->whereKey($this->vendor()->id)->update(['default_account_id' => $payables]);
        $this->assertSame('', $this->openForm(route('expenses.create', ['vendor' => $this->vendor()->id]))['lines'][1]['account']);

        PayablesSetting::query()->delete();
        $this->assertFalse(app(PayablesSettings::class)->keeps(LedgerAccount::query()->findOrFail($payables)));
        $this->assertStringContainsString($option, $this->read(route('expenses.create')));
    }

    public function test_a_vendor_with_an_open_bill_is_not_retired_and_the_page_leads_to_the_bill(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $refused = (string) $this->post(route('contacts.retire', $this->vendor()))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($refused, 'not retired');
        $this->assertStringContainsString('href="'.route('expenses.bills.show', $bill).'"', $refused);
        $this->assertPageSays($refused, 'Back to the vendor');
        $this->assertNull($this->vendor()->retired_at);
    }

    public function test_the_open_bills_at_a_date_are_counted_for_the_years_end(): void
    {
        $this->carryInTheRest();
        $home = app(BillsHome::class);
        $rest = $home->openAt('2027-05-10');
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->assertSame(['count' => $rest['count'] + 1, 'owed_minor' => $rest['owed_minor'] + 5000], $home->openAt('2027-05-10'));
        $this->assertSame($rest, $home->openAt('2027-05-09'), 'before it was dated');
        $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'pay');
        $this->assertSame($rest, $home->openAt('2027-05-10'));
        PayablesSetting::query()->delete();
        $this->assertNull(app(BillsHome::class)->openAt('2027-05-10'));
    }

    public function test_open_bills_are_read_for_many_lines_at_once_as_for_each_alone(): void
    {
        $this->recordBill($this->billForm(), 'bill');
        $keyline = $this->vendor()->id;
        $line = static fn (string $words, ?int $vendor = null, string $date = '2027-05-10'): array => ['words' => $words, 'date' => $date, 'vendor' => $vendor];
        $lines = ['named' => $line('KEYLINE PARTS SUPPLY 77'), 'chosen' => $line('SOMETHING', $keyline), 'two' => $line('Keyline Parts Supply, Corliss Fuel and Auto'), 'none' => $line('SOMETHING'), 'early' => $line('Keyline Parts Supply', null, '2027-05-09'), 'other' => $line('Keyline Parts Supply', $this->vendor('Corliss Fuel and Auto')->id)];
        $counts = array_map(static fn ($open): ?int => $open?->count, app(OpenBillNotices::class)->ofEach($lines));
        $this->assertSame(['named' => 1, 'chosen' => 1, 'two' => null, 'none' => null, 'early' => null, 'other' => null], $counts);
        PayablesSetting::query()->delete();
        $this->assertSame(array_fill_keys(array_keys($lines), null), app(OpenBillNotices::class)->ofEach($lines));
    }
}
