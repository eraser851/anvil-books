<?php

namespace Tests\Feature\Banking;

use App\Banking\BankRules;
use App\Banking\RecordAs;
use App\Http\Banking\RecordWords;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\PayablesSetting;
use App\Models\User;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBillsFromBankLines;
use Tests\Support\SendsBillForms;
use Tests\TestCase;

/**
 * The two of vendor bills in "Record as", their forms, their questions and
 * what they record (mockups/books-0.11, BM311 and BM312), the notice that a
 * line may have paid a bill, and "The bank returned this payment" of a payment
 * of bills. What is refused is App\Banking\BankRecordings' and
 * ReturnedPayments' (BillsAtTheBankTest); here is where the pages say it.
 */
class BillRecordPagesTest extends TestCase
{
    use RecordsBillsFromBankLines;
    use RunsOnEngines;
    use SendsBillForms;

    private const NOTICE = 'Keyline Parts Supply has 1 open bill of $50.00.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillsAtTheBank();
    }

    /** A line of the bank's whose words name Keyline. */
    private function namesKeyline(int $amount, string $date = '2027-05-06'): BankLine
    {
        [$line] = $this->bankLines([[$date, $amount, 'KEYLINE PARTS SUPPLY']]);

        return $line;
    }

    private static function to(BankLine $line, RecordAs $kind): string
    {
        return route('bank.record', [$line, $kind->value]);
    }

    /** @return list<string> what "Record as" offers for a line, by the words of its links */
    private function offered(BankLine $line): array
    {
        $html = (string) $this->get(route('bank.account', $line->account_id))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'to match');
        $links = (new \DOMXPath($this->loadHtml($html)))->query("//li[@id='line-{$line->id}']//details[@class='record-as']//a");

        return array_map(static fn (\DOMNode $link): string => $link->textContent, iterator_to_array($links));
    }

    public function test_record_as_offers_the_two_of_bills_once_bills_have_a_start_date(): void
    {
        [$out, $in] = $this->bankLines([['2027-05-06', -5000], ['2027-05-06', 2000]]);
        $this->assertSame(['Expense', 'Bill payment', 'Transfer', 'Sales tax payment', 'Customer refund', 'The bank returned this payment'], $this->offered($out));
        $this->assertSame(['Customer payment', 'Deposit', 'Vendor refund', 'Vendor credit refunded', 'Transfer', 'The bank returned this payment'], $this->offered($in));

        PayablesSetting::query()->delete();
        $this->assertSame(['Expense', 'Transfer', 'Sales tax payment', 'Customer refund', 'The bank returned this payment'], $this->offered($out));
        $this->assertSame(['Customer payment', 'Deposit', 'Vendor refund', 'Transfer'], $this->offered($in));
        $this->followRedirects($this->get(route('bank.returned', $in)))->assertOk()->assertSee('That line is money in.');

        // Asked for by its address, the form says why nothing can be recorded, and records nothing.
        foreach ([[$out, RecordAs::BillPayment], [$in, RecordAs::VendorCreditRefund]] as [$line, $kind]) {
            $this->assertPageSays((string) $this->get(self::to($line, $kind))->assertOk()->getContent(), 'Bills have no start date yet.');
            $this->post(self::to($line, $kind), ['step' => 'confirm', 'attempt' => '0', 'vendor' => (string) $this->vendor()->id, 'date' => '2027-05-06', 'method' => 'other'])->assertStatus(422);
        }

        $this->assertSame(0, BankMatch::query()->count());

        foreach (RecordAs::cases() as $kind) {
            $this->assertNotSame('', RecordWords::name($kind).RecordWords::noun($kind).RecordWords::lead($kind));
        }
    }

    public function test_a_bill_payment_is_filled_in_from_the_line_asked_about_and_recorded_once(): void
    {
        $bill = $this->billOf(5000);
        $line = $this->namesKeyline(-5000);
        $form = (string) $this->get(self::to($line, RecordAs::BillPayment))->assertOk()->getContent();
        $this->assertStrictMarkup($form, 'the form');
        // BM312: the headings, the words and the totals, in its order.
        $this->assertPageSays($form, 'Record a bill payment', 'One vendor\'s payment and the bills it pays, filled in from the bank\'s line.', 'The amount and the account are the bank\'s line\'s and cannot be changed here.', 'Date paid', 'Starts as the bank\'s date. It may be earlier, never later.', 'Paid from', 'The bank wrote: KEYLINE PARTS SUPPLY', 'Open bills, the oldest due first', 'Payment, the bank\'s line 50.00', 'Applied to bills 50.00', 'Left over 0.00');
        $this->assertSame([["Bill {$bill->id}", 'Jun 4, 2027', '50.00', "Apply to Bill {$bill->id}"]], $this->tableRows($form, 'open bills and what this payment applies to each'));
        $fields = $this->formFields($form);
        $this->assertSame([(string) $this->vendor()->id, '2027-05-06', 'other', '', 'KEYLINE PARTS SUPPLY', [$bill->id => '50.00']], [$fields['vendor'], $fields['date'], $fields['method'], $fields['reference'], $fields['memo'], $fields['apply']]);
        $this->assertArrayNotHasKey('amount', $fields);

        $question = $this->askThe(self::to($line, RecordAs::BillPayment), $fields);
        $this->assertPageSays($question, 'Record this bill payment and match it?', 'Paid from 1010 Checking', 'Vendor Keyline Parts Supply', "It pays Bill {$bill->id}, \$50.00.", 'in the same step.');
        $before = $this->digestOfTheBank();
        $this->askThe(self::to($line, RecordAs::BillPayment), $fields);
        $this->assertSame($before, $this->digestOfTheBank(), 'a question writes nothing');

        $this->recordTwice(self::to($line, RecordAs::BillPayment), $fields)->assertRedirect(route('bank.account', $line->account_id));
        $payment = BillPayment::query()->sole();
        $this->assertSame([5000, 'KEYLINE PARTS SUPPLY', 0], [$payment->amount_minor, $payment->memo, $this->owed($bill)]);
        $this->assertSame(['recorded', 'bill_payment', $payment->id], [($match = BankMatch::query()->sole())->made, $match->document_type, $match->document_id]);
        $page = (string) $this->get(route('bank.matches.show', $match))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('expenses.bills.payments.show', $payment).'"', $page);
        $this->assertPageSays((string) $this->get(route('bank.account.matched', $line->account_id))->assertOk()->getContent(), $payment->label(), 'Recorded from the line');
        $this->assertTheBooksCheck();
    }

    public function test_what_is_left_over_is_kept_only_when_it_is_ticked_and_another_vendor_has_other_bills(): void
    {
        [$bill, $other] = [$this->billOf(3000), $this->recordBill($this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id, 'bill_date' => '2027-05-05']), 'theirs')];
        $line = $this->namesKeyline(-5000);
        $url = self::to($line, RecordAs::BillPayment);
        $fields = $this->openForm($url);
        $this->assertSame([$bill->id => '30.00'], $fields['apply']);
        $refused = (string) $this->post($url, ['action' => 'record'] + $fields)->assertStatus(422)->getContent();
        $this->assertStrictMarkup($refused, 'refused');
        $this->assertPageSays($refused, 'This bill payment wasn\'t recorded.', 'The payment is $20.00 more than it applies. Tick to keep it as credit, or change the amounts.');
        $this->assertStringContainsString('href="#p-keep"', $refused);

        // Another vendor's bills take the place of the first's.
        $theirs = $this->updateForm($url, ['vendor' => (string) $other->contact_id] + $fields, 'totals');
        $this->assertSame([$other->id => '50.00'], $theirs['apply']);
        $this->assertSame('', $theirs['reference'], 'no check number is proposed');

        // A date after the bank's, a vendor not chosen and an amount that is none are each said at its field.
        foreach ([['date' => '2027-05-07', '#p-date'], ['vendor' => '', '#p-vendor'], ['apply' => [$bill->id => 'ten'], "#a-{$bill->id}"], ['apply' => [$bill->id => '40.00'], "#a-{$bill->id}"]] as $wrong) {
            $at = array_pop($wrong);
            $html = (string) $this->post($url, ['action' => 'record', ...$wrong] + $fields)->assertStatus(422)->getContent();
            $this->assertStringContainsString("href=\"{$at}\"", $html, $at);
            $this->assertStrictMarkup($html, $at);
        }

        $this->assertSame(0, BillPayment::query()->count());
        $this->recordTwice($url, ['keep' => '1'] + $fields);
        $this->assertSame(2000, $this->left(BillPayment::query()->sole()));
    }

    public function test_an_amount_or_an_account_sent_is_the_banks_all_the_same(): void
    {
        $this->billOf(5000);
        $url = self::to($this->namesKeyline(-5000), RecordAs::BillPayment);
        $this->recordTwice($url, ['amount' => '1.00', 'account' => (string) $this->accountId('1020'), 'key' => md5('mine')] + $this->openForm($url));
        $payment = BillPayment::query()->sole();
        $this->assertSame([5000, $this->accountId('1010')], [$payment->amount_minor, $payment->account_id]);
        $this->assertNotSame(md5('mine'), $payment->request_key);
    }

    public function test_a_credit_the_vendor_paid_back_is_filled_in_asked_about_and_recorded_once(): void
    {
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-05', 'total_minor' => 3000]), 'a credit');
        $line = $this->namesKeyline(2000);
        $url = self::to($line, RecordAs::VendorCreditRefund);
        $form = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($form, 'the form');
        $this->assertPageSays($form, 'Record a credit refunded', 'Date received', 'Received into', "From {$credit->label()}, May 5, 2027 30.00", 'Credit held on May 6, 2027 30.00', 'This refund 20.00', 'Credit left 10.00');
        $fields = $this->formFields($form);
        $this->assertSame((string) $this->vendor()->id, $fields['vendor']);
        $question = $this->askThe($url, $fields);
        $this->assertPageSays($question, 'Record this refund of a credit and match it?', 'Received into 1010 Checking', "It pays back \$20.00 of {$credit->label()}.");
        $this->recordTwice($url, $fields);
        $refund = VendorCreditRefund::query()->sole();
        $this->assertSame([2000, 1000], [$refund->amount_minor, $this->left($credit)]);
        $this->assertPageSays((string) $this->get(route('bank.account.matched', $line->account_id))->assertOk()->getContent(), $refund->label());

        // More than is held, and a vendor that holds nothing.
        $line = $this->namesKeyline(5000, '2027-05-07');
        $url = self::to($line, RecordAs::VendorCreditRefund);
        $fields = $this->openForm($url);

        foreach ([[], ['vendor' => (string) $this->vendor('Corliss Fuel and Auto')->id], ['vendor' => '']] as $changed) {
            $html = (string) $this->post($url, ['action' => 'record'] + $changed + $fields)->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html, 'refused');
            $this->assertStringContainsString('href="#f-'.($changed === ['vendor' => ''] ? 'vendor' : 'amount').'"', $html);
        }

        $this->assertSame(1, VendorCreditRefund::query()->count());
    }

    public function test_the_notice_of_an_open_bill_is_said_where_the_line_waits_and_in_the_expenses_question_and_stops_nothing(): void
    {
        $this->billOf(5000);
        $line = $this->namesKeyline(-5000);
        $toMatch = route('bank.account', $line->account_id);
        $byHand = route('bank.match', [$line->account_id, 'line' => $line->id]);

        foreach ([$toMatch, $byHand] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStrictMarkup($html, $url);
            $this->assertPageSays($html, self::NOTICE.' If this paid it, record it as a bill payment, so the cost is counted once.');
        }

        // The question of an expense, to the vendor or to none: with the way to the payment's form, for the vendor chosen.
        $url = self::to($line, RecordAs::Expense);
        $rows = ['lines' => [1 => ['account' => (string) $this->accountId('5010'), 'amount' => '50.00', 'memo' => '']]];
        $keyline = (string) $this->vendor()->id;

        foreach (['' => [], $keyline => ['vendor' => $keyline]] as $vendor => $query) {
            $question = $this->askThe($url, ['vendor' => (string) $vendor] + $rows + $this->openForm($url));
            $this->assertPageSays($question, self::NOTICE.' If this paid it, record it as a bill payment, so the cost is counted once.', 'Record and match');
            $this->assertStringContainsString('<a href="'.e(route('bank.record', [$line, 'bill_payment'] + $query)).'">record it as a bill payment</a>', $question);
        }

        // Another vendor chosen has none open: nothing is said, whatever the bank's words.
        $other = $this->askThe($url, ['vendor' => (string) $this->vendor('Corliss Fuel and Auto')->id] + $rows + $this->openForm($url));
        $this->assertStringNotContainsString('open bill', $other);
        $this->recordTwice($url, $rows + $this->openForm($url));
        $this->assertSame(1, BankMatch::query()->count(), 'it stops nothing');
    }

    public function test_an_expense_from_a_line_is_refused_payables_at_its_line(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -5000]]);
        $url = self::to($line, RecordAs::Expense);
        $this->assertStringNotContainsString('2100 Accounts payable</option>', (string) $this->get($url)->assertOk()->getContent());
        $sent = ['vendor' => (string) $this->vendor()->id, 'lines' => [1 => ['account' => (string) $this->accountId('2100'), 'amount' => '50.00', 'memo' => '']]] + $this->openForm($url);
        $refused = (string) $this->answerThe($url, $this->askThe($url, $sent))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($refused, 'refused');
        $this->assertStringContainsString('href="#l1-account"', $refused);
        $this->assertPageSays($refused, '2100 Accounts payable moves only through bills. Choose another account.');
        $this->assertSame(0, BankMatch::query()->count());
    }

    public function test_a_line_a_rule_calls_an_expense_says_it_too_and_a_rule_on_payables_records_nothing(): void
    {
        $this->billOf(5000);
        $line = $this->namesKeyline(-5000);
        $rule = app(BankRules::class)->make(['account_id' => $line->account_id, 'how' => 'contains', 'text' => 'KEYLINE', 'direction' => 'out', 'amount_minor' => null, 'kind' => 'expense', 'contact_id' => $this->vendor()->id, 'to_account_id' => $this->accountId('5010'), 'memo' => null]);
        $list = (string) $this->get(route('bank.account', $line->account_id))->assertOk()->getContent();
        $question = (string) $this->get(route('bank.record-each', $line->account_id))->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'together');
        $this->assertPageSays($list, self::NOTICE);
        $this->assertPageSays($question, self::NOTICE);

        // One written before bills began, to an account they now keep: recorded from, it is refused with the reason.
        DB::table('bank_rules')->where('id', $rule->id)->update(['to_account_id' => $this->accountId('2100')]);
        $form = $this->formFields((string) $this->get(route('bank.record-each', $line->account_id))->assertOk()->getContent());
        $form['row'][0]['on'] = '1';
        $done = $this->followRedirects($this->post(route('bank.record-each.store', $line->account_id), $form));
        $this->assertPageSays((string) $done->assertOk()->getContent(), 'Payables move only through bills', 'Nothing was recorded for it.');
        $this->assertSame(0, BankMatch::query()->count());
    }

    public function test_no_notice_when_two_vendors_fit_or_none_or_the_money_came_in(): void
    {
        $this->billOf(5000);
        $this->bankLines([['2027-05-06', 5000, 'KEYLINE PARTS SUPPLY'], ['2027-05-06', -4100, 'KEYLINE PARTS'], ['2027-05-06', -4200, 'KEYLINE PARTS SUPPLY and CORLISS FUEL AND AUTO']]);
        $this->get(route('bank.account', $this->accountId('1010')))->assertOk()->assertDontSee('open bill');
        Contact::query()->whereKey($this->vendor()->id)->update(['is_vendor' => false]);
        $line = $this->namesKeyline(-5000);
        $this->get(route('bank.account', $line->account_id))->assertOk()->assertDontSee('open bill');
        $this->assertSame('', $this->openForm(self::to($line, RecordAs::BillPayment))['vendor']);
    }

    public function test_a_payment_of_bills_the_bank_returned_is_picked_asked_about_and_recorded_once(): void
    {
        [$payment, $savings, $another] = [$this->paidBills(5000), $this->paidBills(5000, code: '1020'), $this->paidBills(4100)];
        $bill = $payment->applications()->sole()->vendor_bill_id;
        [$back] = $this->bankLines([['2027-05-08', 5000, 'RETURNED ITEM']]);
        $url = route('bank.returned', $back);
        $pick = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($pick, 'the pick');
        $this->assertPageSays($pick, 'The bank returned this payment', 'A bill payment of yours that did not hold. Choose which one the bank put back.', 'Bill payments of 50.00 that stand', "{$payment->label()}, Keyline Parts Supply", "Other, paid May 5, 2027, for Bill {$bill}.");
        $this->assertStringNotContainsString($savings->label().',', $pick);
        $this->assertStringNotContainsString($another->label().',', $pick);

        $this->post($url, ['attempt' => '0'])->assertStatus(422)->assertSee('Choose which payment the bank took back.');
        $this->post($url, ['attempt' => '0', 'payment' => (string) $another->id])->assertStatus(422);
        $this->post($url, ['attempt' => '1', 'payment' => (string) $payment->id])->assertStatus(422)->assertSee('This line has changed since you opened the form');
        $this->assertSame(0, DocumentVoid::query()->count());

        $asked = (string) $this->post($url, ['attempt' => '0', 'payment' => (string) $payment->id])->assertOk()->getContent();
        $this->assertStrictMarkup($asked, 'the question');
        $this->assertPageSays($asked, "Record that the bank returned {$payment->label()}?", "{$payment->label()} is voided, dated May 8, 2027. What it paid is owed again: Bill {$bill} by \$50.00.", '1010 Checking goes up by $50.00 on May 8, 2027', 'One entry: the void');
        $this->assertSame(0, DocumentVoid::query()->count(), 'a question writes nothing');

        $done = $this->answerThe($url, $asked)->assertRedirect(route('expenses.bills.payments.show', $payment));
        $page = (string) $this->followRedirects($done)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'done');
        $this->assertPageSays($page, 'The return is recorded and matched.', "{$payment->label()} is void from May 8, 2027.", "Bill {$bill} is owed again.", 'Returned by the bank May 8, 2027');
        $this->assertPageSays((string) $this->followRedirects($this->answerThe($url, $asked))->assertOk()->getContent(), 'This form was sent already.');
        $this->assertSame([1, 1, 5000], [DocumentVoid::query()->count(), BankMatch::query()->count(), $this->owed($payment->applications()->first()->bill)]);
        $this->assertTheBooksCheck();

        [$none] = $this->bankLines([['2027-05-09', 777]]);
        $this->assertPageSays((string) $this->get(route('bank.returned', $none))->assertOk()->getContent(), 'No bill payment of 7.77 stands from 1010 Checking.');
    }

    public function test_someone_who_may_only_read_the_books_sees_the_notice_and_records_nothing(): void
    {
        $this->billOf(5000);
        $line = $this->namesKeyline(-5000);
        $reader = User::query()->forceCreate(['id' => 2, 'name' => 'A reader', 'email' => 'reader@example.test', 'password' => 'not-a-real-hash']);
        Gate::before(static fn (User $user, string $gate): ?bool => $user->id === 2 && $gate === 'view-books' ? true : null);
        $this->actingAs($reader);
        $this->get(route('bank.account', $line->account_id))->assertOk()->assertSee(self::NOTICE)->assertDontSee('Record as');
        $this->get(self::to($line, RecordAs::BillPayment))->assertForbidden();
        $this->post(self::to($line, RecordAs::BillPayment), ['step' => 'confirm'])->assertForbidden();
    }
}
