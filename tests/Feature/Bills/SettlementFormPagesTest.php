<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPaymentRuns;
use App\Contacts\Contacts;
use App\Expenses\Receipts;
use App\Expenses\Vendors;
use App\Http\Bills\BillLinks;
use App\Http\Bills\SettlementWords;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsBills;
use Tests\Support\SendsBillForms;
use Tests\TestCase;

/**
 * The pages bills are paid and credited through (the bills plan's sections B
 * and C; mockups/books-0.11, BM285 to BM302 and BM317), on small books: what
 * the server fills in each form, every refusal at its field with nothing
 * written, the one question before anything is recorded, a form sent twice,
 * and the voids with their copies.
 */
class SettlementFormPagesTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsBills;
    use RunsOnEngines;
    use SendsBillForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    private function bill(int $total = 5000, string $date = '2027-05-05', ?Contact $vendor = null, ?string $number = null): VendorBill
    {
        return $this->recordBill($this->billForm(['bill_date' => $date, 'total_minor' => $total, 'number' => $number, 'contact_id' => ($vendor ?? $this->vendor())->id]), 'bill '.random_int(0, PHP_INT_MAX));
    }

    private function newVendor(string $name): Contact
    {
        return app(Contacts::class)->create(['name' => $name, 'is_customer' => false, 'is_vendor' => true]);
    }

    /** The 10th of June, with May closed. */
    private function inJune(): void
    {
        $this->travelTo('2027-06-10 12:00:00');
        app(Lock::class)->close('2027-05-31');
    }

    /** What a page says at each field, and that nothing was written. @param array<string, mixed> $form @return array<string, string> */
    private function refusedAt(string $url, array $form, string $what): array
    {
        $before = $this->rowsWritten();
        $html = (string) $this->post($url, $form + ['action' => 'record'])->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, $what);
        $this->assertSame($before, $this->rowsWritten(), "{$what} wrote something");
        $xpath = new \DOMXPath($this->loadHtml($html));
        $said = [];

        foreach ($xpath->query('//div[contains(@class, "error-summary")]//li | //div[contains(@class, "error-summary")]/p') as $row) {
            /** @var \DOMElement $row */
            $link = $xpath->query('./a[starts-with(@href, "#")]', $row)->item(0);
            $id = $link instanceof \DOMElement ? substr($link->getAttribute('href'), 1) : count($said);
            $said[$id] = trim((string) preg_replace('/\s+/', ' ', $row->textContent));

            if (is_string($id)) {
                $this->assertSame('true', $xpath->query("//*[@id='{$id}']")->item(0)?->attributes?->getNamedItem('aria-invalid')?->nodeValue, "{$what}: {$id} is marked");
            }
        }

        return $said;
    }

    public function test_the_payment_form_fills_the_oldest_due_first_and_never_over_what_was_typed(): void
    {
        $url = route('expenses.bills.payments.store');
        $late = $this->bill(3000, '2027-05-08', number: 'K-2');
        $early = $this->bill(5000, '2027-05-02', number: 'K-1');
        $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => '0099']), 'a check');

        // Empty: a vendor to choose, today, the first account, and the check after the last.
        $form = $this->openForm($url);
        $this->assertSame(['', '2027-05-10', '', (string) $this->accountId('1010'), 'check', '0100'], [$form['vendor'], $form['date'], $form['amount'], $form['account'], $form['method'], $form['reference']]);
        $this->assertArrayNotHasKey('apply', $form);
        $this->get($url)->assertSee('Choose the vendor, then Update totals')->assertSee('The next after the check dated latest from 1010 Checking');

        $form = $this->updateForm($url, ['vendor' => (string) $this->vendor()->id, 'amount' => '60'] + $form);
        $this->assertEquals([$early->id => '50.00', $late->id => '10.00'], $form['apply']);
        $this->assertSame([$early->id, $late->id], array_keys($form['apply']), 'the oldest due first');
        // Another amount fills them again; a typed one is left as it is.
        $form = $this->updateForm($url, ['amount' => '90.00'] + $form);
        $this->assertEquals([$early->id => '50.00', $late->id => '30.00'], $form['apply']);
        $form['apply'][$late->id] = '5.00';
        $form = $this->updateForm($url, ['amount' => '70.00'] + $form);
        $this->assertEquals([$early->id => '50.00', $late->id => '5.00'], $form['apply']);
        $html = (string) $this->post($url, ['action' => 'update'] + $form)->getContent();
        $this->assertPageSays($html, 'Payment 70.00', 'Applied to bills 55.00', 'Left over 15.00', 'Keep the rest, $15.00, as a credit with Keyline Parts Supply');
        $this->assertMatchesRegularExpression('~>Bill 2</a> <span class="doc-ref">K-1</span>.*?Jun 1, 2027.*?data-label="Owed">50\.00<.*?>Bill 1</a>~s', $html);

        // Ticked, it holds for that rest alone.
        $kept = $this->updateForm($url, ['keep' => '1'] + $form);
        $this->assertSame('1', $kept['keep']);
        $this->assertArrayNotHasKey('keep', $this->updateForm($url, ['amount' => '71.00'] + $kept));

        // The number goes with the method and the account, unless it was typed.
        $other = $this->updateForm($url, ['method' => 'bank_transfer'] + $form);
        $this->assertSame('', $other['reference']);
        $this->post($url, ['action' => 'update'] + $other)->assertSee('<label for="p-ref">Reference</label>', false);
        $this->assertSame('X-1', $this->updateForm($url, ['method' => 'bank_transfer', 'reference' => 'X-1'] + $form)['reference']);

        // For one bill, and for a vendor: what is owed, and that vendor's bills.
        $one = $this->openForm("{$url}?bill={$late->id}");
        $this->assertSame(['30.00', '30.00'], [$one['amount'], $one['apply'][$late->id]]);
        $this->assertSame('', $one['apply'][$early->id]);
        $this->assertCount(2, $this->openForm($url.'?vendor='.$this->vendor()->id)['apply']);
        $this->assertSame('', $this->openForm("{$url}?vendor=x&bill[]=1")['vendor']);

        // A vendor owed nothing: paid in advance, its rest a credit.
        $ann = $this->newVendor('Ann');
        $html = (string) $this->post($url, ['action' => 'update', 'vendor' => (string) $ann->id, 'amount' => '20.00'] + $this->openForm($url))->assertOk()->getContent();
        $this->assertPageSays($html, 'No open bill: the payment will be kept as a credit. Ann is owed nothing on May 10, 2027.', 'Keep the rest, $20.00, as a credit with Ann');
        $question = $this->askThe($url, ['keep' => '1'] + $this->formFields($html));
        $this->assertPageSays($question, 'It pays no bill now.', 'The rest, $20.00, is kept as a credit with Ann.');
    }

    public function test_a_payments_question_says_all_of_it_and_its_answer_records_it_once(): void
    {
        $url = route('expenses.bills.payments.store');
        $bill = $this->bill(5000);
        $form = ['reference' => '1210', 'memo' => 'By post', 'keep' => '1'] + $this->updateForm($url, ['amount' => '70.00', 'key' => md5('a payment')] + $this->openForm("{$url}?vendor={$this->vendor()->id}"));
        $before = $this->rowsWritten();
        $question = $this->askThe($url, $form);
        $this->assertPageSays($question, 'Record this payment?', 'Vendor Keyline Parts Supply', 'Date paid May 10, 2027', 'Paid from 1010 Checking', 'Method Check 1210', 'Amount $70.00', 'Memo By post', 'Left in the account',
            'It pays Bill 1, $50.00.', 'The rest, $20.00, is kept as a credit with Keyline Parts Supply.', 'It posts to the books on May 10, 2027: 1010 Checking and 2100 Accounts payable both down by $70.00, Keyline Parts Supply named on every line.');
        $this->assertSame($before, $this->rowsWritten(), 'a question writes nothing');
        $back = $this->formFields((string) $this->post($url, ['step' => 'edit'] + $this->formFields($question))->assertOk()->getContent());

        foreach (['vendor', 'date', 'amount', 'account', 'method', 'reference', 'memo', 'apply', 'keep', 'key'] as $name) {
            $this->assertEquals($form[$name], $back[$name], "{$name}, back at the form");
        }

        $this->recordTwice($url, $form)->assertRedirect(route('expenses.bills.payments.show', 1));
        $this->assertSame(1, BillPayment::query()->count());
        $this->assertSame([0, 2000], [$this->owed($bill), $this->left(BillPayment::query()->sole())]);
        $page = (string) $this->get(route('expenses.bills.payments.show', 1))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the payment');
        $this->assertPageSays($page, 'already', 'Credit left', 'Applied to bills 50.00', 'Left as credit 20.00', 'Memo By post', 'Recorded May 10, 2027 by');

        // From a card, what is owed on it.
        $this->bill(1000);
        $card = $this->updateForm($url, ['account' => (string) $this->accountId('2010'), 'method' => 'card', 'amount' => '10.00'] + $this->openForm("{$url}?vendor={$this->vendor()->id}"));
        $this->assertPageSays($this->askThe($url, $card), 'Owed on the card after it', '2010 Credit card owed up by $10.00');
        // A number a check has is pointed out, not refused.
        $again = $this->updateForm($url, ['amount' => '10.00'] + $this->openForm("{$url}?vendor={$this->vendor()->id}"));
        $this->assertSame('1211', $again['reference']);
        $this->assertPageSays($this->askThe($url, ['reference' => '1210'] + $again), 'Check 1210 is used on 1010 Checking already: Bill payment 1, May 10, 2027.');
        $this->assertTheBooksCheck('after a payment');
    }

    public function test_every_refusal_of_a_payment_is_at_its_field_with_nothing_written(): void
    {
        $url = route('expenses.bills.payments.store');
        $bill = $this->bill(5000);
        $this->inJune();
        $good = $this->updateForm($url, ['amount' => '50.00'] + $this->openForm("{$url}?vendor={$this->vendor()->id}"));
        $row = "a-{$bill->id}";

        foreach ([
            'nothing given' => [['vendor' => '', 'amount' => '', 'account' => '', 'date' => ''], ['p-vendor', 'p-amount', 'p-account']],
            'no date' => [['date' => 'soon'], ['p-date']],
            'a closed month' => [['date' => '2027-05-20'], ['p-date']],
            'an amount that is none' => [['amount' => 'fifty'], ['p-amount']],
            'nothing paid' => [['amount' => '0.00', 'apply' => [$bill->id => '']], ['p-amount']],
            'a rest not kept' => [['amount' => '60.00', 'apply' => [$bill->id => '50.00'], 'filled' => []], ['p-keep']],
            'more than the payment' => [['amount' => '40.00', 'filled' => []], ['p-amount']],
            'more than the bill' => [['amount' => '60.00', 'filled' => [], 'apply' => [$bill->id => '60.00']], [$row]],
            'an amount on the bill that is none' => [['apply' => [$bill->id => 'x'], 'filled' => []], [$row]],
            'an account that holds no money' => [['account' => (string) $this->accountId('5010')], ['p-account']],
            'no such method' => [['method' => 'barter'], ['p-method']],
            'a long memo and reference' => [['memo' => str_repeat('m', 501), 'reference' => str_repeat('9', 101)], ['p-ref', 'p-memo']],
        ] as $what => [$sent, $at]) {
            $said = $this->refusedAt($url, $sent + $good, $what);
            $this->assertEqualsCanonicalizing($at, array_keys($said), $what.': '.json_encode($said));
        }

        $this->assertSame('The payment is $10.00 more than it applies. Tick to keep it as credit, or change the amounts.', $this->refusedAt($url, ['amount' => '60.00', 'filled' => []] + $good, 'a rest')['p-keep']);
        $this->assertStringStartsWith('The books are closed through May 31, 2027, so a payment can\'t be dated May 20, 2027.', $this->refusedAt($url, ['date' => '2027-05-20'] + $good, 'closed')['p-date']);

        // A question answered after the bill was paid elsewhere: the form comes back, the bill no longer on it.
        $question = $this->askThe($url, $good);
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-06-10'], [[$bill, 5000]]), 'elsewhere');
        $before = $this->rowsWritten();
        $html = (string) $this->answerThe($url, $question)->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'paid elsewhere');
        $this->assertPageSays($html, 'The payment wasn\'t recorded.', 'Bill 1', 'No open bill');
        $this->assertSame($before, $this->rowsWritten());
    }

    public function test_a_run_pays_the_ticked_bills_with_the_numbers_on_its_question(): void
    {
        $url = route('expenses.bills.payments.run.store');
        [$bea, $ann] = [$this->newVendor('Bea'), $this->newVendor('Ann')];
        [$b, $a, $late, $c] = [$this->bill(2000, vendor: $bea), $this->bill(1000, '2027-05-04', $ann, 'A-1'), $this->bill(500, vendor: $ann), $this->carryInABill()];
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'the run');
        $form = ['key' => md5('a run')] + $this->formFields($html);
        $this->assertArrayNotHasKey('pay', $form);
        $rows = $this->tableRows($html, 'Open bills on May 10, 2027, by vendor, then the oldest due first');
        $this->assertSame([['Bill 2 A-1', 'Ann'], ['Bill 3', 'Ann'], ['Bill 1', 'Bea'], ['Bill 4 K-1 Carried in', 'Keyline Parts Supply']], array_map(static fn (array $row): array => [$row[1], $row[2]], $rows));
        $this->assertPageSays($html, 'Ticked: 0 bills, 0 vendors', 'A ticked bill is paid in full.', 'These payments 0.00');

        // The sums of what is ticked, on "Update totals".
        $form['pay'] = [$a->id => '1', $b->id => '1', $late->id => '1'];
        $html = (string) $this->post($url, ['action' => 'update'] + $form)->assertOk()->getContent();
        $this->assertPageSays($html, 'Ticked: 3 bills, 2 vendors', '35.00', 'These payments −35.00', 'Left after them');
        $this->assertEquals($form['pay'], $this->formFields($html)['pay']);

        $before = $this->rowsWritten();
        $question = $this->askThe($url, $form);
        $this->assertPageSays($question, 'Record these 2 payments?', 'Give the numbers on the checks you wrote.', 'Each payment is recorded on its own.', '1010 Checking and 2100 Accounts payable both down by $35.00', 'The two entries, line by line');
        $this->assertSame([['Ann', 'Bill 2, Bill 3', '15.00'], ['Bea', 'Bill 1', '20.00']], array_map(static fn (array $row): array => array_slice($row, 0, 3), $this->tableRows($question, 'The payments, one for each vendor, by name')));

        // Numbers typed there, and back: they are kept for the next question, and dropped for another account.
        $typed = array_replace($this->formFields($question), ['check' => [$ann->id => '77', $bea->id => '']]);
        $back = (string) $this->post($url, ['step' => 'edit'] + $typed)->assertOk()->getContent();
        $this->assertStrictMarkup($back, 'back at the bills');
        $back = $this->formFields($back);
        $this->assertEquals($form['pay'], $back['pay']);
        $this->assertSame('77', $this->formFields($this->askThe($url, $back))['check'][$ann->id]);
        $this->assertSame('', $this->formFields($this->askThe($url, ['account' => (string) $this->accountId('1020')] + $back))['check'][$ann->id]);

        // Too long, or odd in a way not said yet: asked again, with nothing written.
        $long = $this->post($url, ['step' => 'confirm', 'check' => [$ann->id => str_repeat('7', 101), $bea->id => '78']] + $typed);
        $html = (string) $long->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'a long number');
        $this->assertStringContainsString('href="#ck-0"', $html);
        $this->assertSame('78', $this->formFields($html)['check'][$bea->id]);
        $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => '77']), 'a check');
        $before = $this->rowsWritten();
        $answer = ['step' => 'confirm', 'check' => [$ann->id => '77', $bea->id => '78']] + $typed;
        $told = (string) $this->post($url, $answer)->assertOk()->getContent();
        $this->assertPageSays($told, 'Ann: Check 77 is used on 1010 Checking already: Expense 1, May 10, 2027.');
        $this->assertSame($before, $this->rowsWritten());

        // Told, it is the person's to say.
        $done = route('expenses.bills.payments.runs.show', md5('a run'));
        $this->answerThe($url, $told)->assertRedirect($done);
        $this->answerThe($url, $told)->assertRedirect($done);
        $this->assertSame(['77', '78'], BillPayment::query()->orderBy('id')->pluck('reference')->all());
        $page = (string) $this->get($done)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the run\'s page');
        $this->assertPageSays($page, 'Payments recorded', '2 payments were recorded, $35.00 in all.', 'What was recorded', '2 payments');
        $rows = $this->tableRows($page, 'The payments, one for each vendor, by name');
        $this->assertSame(['Ann', 'Bill 2, Bill 3', '15.00'], array_slice($rows[0], 0, 3));
        $this->assertStringStartsWith('Bill payment 1, check 77, J-', $rows[0][3]);
        // From another browser the same page is drawn from the books.
        $this->flushSession();
        $this->actingAs($this->app['auth']->user());
        $this->assertSame($rows, $this->tableRows((string) $this->get($done)->assertOk()->getContent(), 'The payments, one for each vendor, by name'));
        $this->get(route('expenses.bills.payments.runs.show', md5('no run')))->assertNotFound();
        $this->assertTheBooksCheck('after a run');
    }

    public function test_a_run_names_the_vendor_it_could_not_pay_and_its_first_result_stands(): void
    {
        $url = route('expenses.bills.payments.run.store');
        [$ann, $bea] = [$this->newVendor('Ann'), $this->newVendor('Bea')];
        [$a, $b] = [$this->bill(1000, vendor: $ann), $this->bill(2000, vendor: $bea)];
        $question = $this->askThe($url, ['pay' => [$a->id => '1', $b->id => '1'], 'key' => md5('a run')] + $this->openForm($url));
        $part = $this->payBills($this->billPaymentForm(['contact_id' => $bea->id, 'amount_minor' => 500], [[$b, 500]]), 'elsewhere');
        $checks = [$ann->id => '1208', $bea->id => '1209'];
        $done = route('expenses.bills.payments.runs.show', md5('a run'));
        $this->answerThe($url, $question, ['check' => $checks])->assertRedirect($done);
        $page = (string) $this->get($done)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'a part of a run');
        $this->assertPageSays($page, '1 of 2 payments recorded', 'The payment to Bea wasn\'t recorded.', 'Nothing was recorded for that vendor. If you have written check 1209, keep it back or record it another way.', '1 payment was recorded. It stands: the refusal of one payment does not undo another.', 'What was asked for');
        $rows = $this->tableRows($page, 'Each payment and whether it was recorded');
        $this->assertSame(['Bea', 'Bill 2', '20.00', 'Not recorded'], $rows[1]);
        $this->assertStringStartsWith('Recorded Bill payment 2, check 1208, J-', $rows[0][3]);

        // Sent again, even when it could now be paid: its first result.
        $this->voidIt($part);
        $before = $this->rowsWritten();
        $this->answerThe($url, $question, ['check' => $checks])->assertRedirect($done);
        $this->assertSame($before, $this->rowsWritten());
        $this->assertPageSays((string) $this->get($done)->getContent(), '1 of 2 payments recorded');

        // One vendor alone, refused: no payment at all.
        $question = $this->askThe($url, ['pay' => [$b->id => '1'], 'key' => md5('another')] + $this->openForm($url));
        $this->assertPageSays($question, 'Record this payment?', 'Record 1 payment', 'The entry, line by line');
        $this->payBills($this->billPaymentForm(['contact_id' => $bea->id, 'amount_minor' => 500], [[$b, 500]]), 'elsewhere again');
        $this->answerThe($url, $question)->assertRedirect(route('expenses.bills.payments.runs.show', md5('another')));
        $page = (string) $this->get(route('expenses.bills.payments.runs.show', md5('another')))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'no payment');
        $this->assertPageSays($page, 'No payment recorded', 'Not recorded');
        $this->assertPageSays($page, 'If you have written check 1209, keep it back or record it another way.');
    }

    public function test_every_refusal_of_a_run_is_at_its_field_with_nothing_written(): void
    {
        $url = route('expenses.bills.payments.run.store');
        $empty = (string) $this->get($url)->assertOk()->getContent();
        $this->assertPageSays($empty, 'No bill is owed on May 10, 2027.');
        $bill = $this->bill(5000);
        $this->inJune();
        $later = $this->bill(2000, '2027-06-09');
        $form = ['pay' => [$bill->id => '1']] + $this->openForm($url);

        foreach ([
            'nothing ticked' => [['pay' => []], ["r-bill-{$bill->id}"]],
            'no date' => [['date' => 'soon'], ['r-date']],
            'a closed month' => [['date' => '2027-05-20'], ['r-date']],
            'no account' => [['account' => ''], ['r-account']],
            'an account that holds no money' => [['account' => (string) $this->accountId('5010')], ['r-account']],
            'no such method' => [['method' => 'barter'], ['r-method']],
            'before a bill of it' => [['date' => '2027-06-06', 'pay' => [$later->id => '1']], [0]],
        ] as $what => [$sent, $at]) {
            $said = $this->refusedAt($url, $sent + $form, $what);
            $this->assertSame($at, array_values(array_intersect(array_keys($said), $at)), $what.': '.json_encode($said));
        }

        $this->assertSame('Tick at least one bill to pay.', $this->refusedAt($url, ['pay' => []] + $form, 'nothing')["r-bill-{$bill->id}"]);
        // From a card, in other words than a check's.
        $question = $this->askThe($url, ['account' => (string) $this->accountId('2010'), 'method' => 'card'] + $form);
        $this->assertPageSays($question, 'Reference', '2010 Credit card, owed on June 10, 2027', 'Owed after them');
        $this->assertStringNotContainsString('Check number', $question);
    }

    /** @return array<string, mixed> a credit as its form sends it: $20.00 of parts from Keyline */
    private function typedCredit(array $fields = [], string $key = 'a credit'): array
    {
        $vendor = (string) $this->vendor()->id;

        return $fields + ['key' => md5($key), 'vendor' => $vendor, 'vendor_shown' => $vendor, 'filled' => '', 'number' => 'KC-5', 'bill' => '', 'amount' => '20.00', 'date' => now()->format('Y-m-d'), 'memo' => 'Strings back', 'lines' => [1 => ['account' => (string) $this->accountId('5010'), 'amount' => $fields['amount'] ?? '20.00', 'memo' => '']]];
    }

    public function test_a_credit_is_recorded_for_a_bill_or_for_none_with_its_receipts(): void
    {
        $url = route('expenses.bills.credits.store');
        $bill = $this->bill(5000, number: 'K-7');
        $form = $this->openForm("{$url}?bill={$bill->id}");
        $this->assertSame([(string) $this->vendor()->id, (string) $bill->id, '2027-05-10'], [$form['vendor'], $form['bill'], $form['date']]);
        $this->get($url)->assertSee('None: a credit on its own')->assertDontSee('Bill 1, K-7, $50.00');
        $this->get("{$url}?vendor={$this->vendor()->id}")->assertSee('Bill 1, K-7, $50.00');
        $this->assertCount(2, $this->updateForm($url, $form, 'add')['lines']);

        $before = $this->rowsWritten();
        $question = $this->askThe($url, $this->typedCredit(['bill' => (string) $bill->id]));
        $this->assertPageSays($question, 'Record this credit?', 'The vendor\'s number KC-5', 'On bill Bill 1', 'Amount $20.00', '$20.00 is applied to Bill 1.', 'Receipts');
        $this->assertSame($before, $this->rowsWritten());
        $bad = $this->post($url, ['step' => 'confirm'] + $this->formFields($question) + ['receipts' => [self::upload(['name' => 'notes.pdf', 'bytes' => 'not one'])]]);
        $this->assertStrictMarkup((string) $bad->assertStatus(422)->getContent(), 'a file that is none');
        $this->assertSame($before, $this->rowsWritten());

        $answer = ['step' => 'confirm'] + $this->formFields($question);
        $this->post($url, $answer + ['receipts' => [self::upload(['name' => 'KC-5.pdf', 'bytes' => $this->receiptPdf()])]])->assertRedirect(route('expenses.bills.credits.show', 1));
        $page = (string) $this->get(route('expenses.bills.credits.show', 1))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the credit');
        $this->assertPageSays($page, 'Vendor credit 1 was recorded', 'Applied', 'On bill Bill 1', 'Memo Strings back', 'KC-5.pdf', 'Where the credit went', 'Applied to its bill at once, up to what was owed on it.', 'Left as credit 0.00');
        $this->post($url, $answer)->assertRedirect(route('expenses.bills.credits.show', 1));
        $this->assertSame([1, 3000], [VendorCredit::query()->count(), $this->owed($bill)]);

        // Its receipts, as a bill's: opened, added, taken off.
        $this->get(route('expenses.bills.credits.receipt', [1, 1]))->assertOk();
        $this->get(route('expenses.bills.receipt', [1, 1]))->assertNotFound();
        $this->post(route('expenses.bills.credits.receipts.store', 1), ['key' => md5('more'), 'file' => self::upload(['name' => 'more.pdf', 'bytes' => $this->receiptPdf('more')])])->assertRedirect(route('expenses.bills.credits.show', 1));
        $refused = (string) $this->post(route('expenses.bills.credits.receipts.store', 1), ['key' => md5('none')])->assertStatus(422)->getContent();
        $this->assertPageSays($refused, 'Vendor credit 1', 'The receipt wasn\'t added.');
        $off = route('expenses.bills.credits.receipt.remove', [1, 2]);
        $this->assertStrictMarkup((string) $this->get($off)->assertOk()->getContent(), 'a credit\'s receipt taken off');
        $this->post($off, ['step' => 'confirm', 'key' => md5('off'), 'reason' => ''])->assertRedirect();
        $this->assertCount(1, Receipts::of(VendorCredit::query()->sole()));

        // The next form names the credits before it, and holds what is left to credit.
        $this->assertPageSays((string) $this->get("{$url}?bill={$bill->id}")->getContent(), 'Vendor credit 1 already took $20.00 off this bill.');
        $said = $this->refusedAt($url, $this->typedCredit(['bill' => (string) $bill->id, 'amount' => '30.01'], 'over'), 'over the bill');
        $this->assertSame(['c-amount' => 'Vendor credit 1 already took $20.00 off Bill 1. With this $30.01 its credits would come to $50.01, more than the bill\'s $50.00. Lower this one, or record it with no bill.'], $said);

        // R82: a bill paid in full takes one still, which is then all left.
        $this->payBills($this->billPaymentForm(['amount_minor' => 3000], [[$bill, 3000]]), 'the rest');
        $html = (string) $this->get(route('expenses.bills.show', $bill))->getContent();
        $this->assertStringContainsString(e(route('expenses.bills.credits.create', ['bill' => $bill->id])), $html);
        $this->assertStringNotContainsString(e(route('expenses.bills.payments.create', ['bill' => $bill->id])), $html);
        $this->assertPageSays($html, 'A payment is not available');
        $this->recordTwice($url, $this->typedCredit(['bill' => (string) $bill->id, 'amount' => '30.00'], 'the rest of it'));
        $this->assertSame(3000, $this->left(VendorCredit::query()->findOrFail(2)));
        $this->assertPageSays((string) $this->get(route('expenses.bills.credits.show', 2))->getContent(), 'Credit left', 'Nothing used or paid back yet.');
        $this->assertPageSays((string) $this->get(route('expenses.bills.show', $bill))->getContent(), 'A credit is not available');
        $this->assertTheBooksCheck('after two credits');
    }

    public function test_every_refusal_of_a_credit_is_at_its_field_with_nothing_written(): void
    {
        $url = route('expenses.bills.credits.store');
        $this->inJune();
        $this->bill(5000, '2027-06-09');

        foreach ([
            'nothing given' => [['vendor' => '', 'vendor_shown' => '', 'amount' => '', 'lines' => [1 => ['account' => '', 'amount' => '', 'memo' => '']]], ['c-vendor', 'c-amount', 'l1-account']],
            'no date' => [['date' => 'soon'], ['c-date']],
            'a closed month' => [['date' => '2027-05-20'], ['c-date']],
            'before its bill' => [['date' => '2027-06-08', 'bill' => '1'], ['c-date']],
            'a bill that is not there' => [['bill' => '99'], ['c-bill']],
            'a long number' => [['number' => str_repeat('n', 201)], ['c-number']],
            'a cent short' => [['lines' => [1 => ['account' => (string) $this->accountId('5010'), 'amount' => '19.99', 'memo' => '']]], ['c-amount']],
            'an account no bill names' => [['lines' => [1 => ['account' => (string) $this->accountId('1010'), 'amount' => '20.00', 'memo' => '']]], ['l1-account']],
            'more than its bill' => [['bill' => '1', 'amount' => '50.01', 'lines' => [1 => ['account' => (string) $this->accountId('5010'), 'amount' => '50.01', 'memo' => '']]], ['c-amount']],
        ] as $what => [$sent, $at]) {
            $said = $this->refusedAt($url, $sent + $this->typedCredit(), $what);
            $this->assertEqualsCanonicalizing($at, array_keys($said), $what.': '.json_encode($said));
        }
    }

    public function test_a_credit_is_used_the_oldest_first_and_taken_off_with_a_reason(): void
    {
        $url = route('expenses.bills.credits.use.store');
        $vendor = $this->vendor();
        $this->assertPageSays((string) $this->get("{$url}?vendor={$vendor->id}")->assertOk()->getContent(), 'No credit to use', 'Keyline Parts Supply holds nothing of yours on May 10, 2027.');
        $rest = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'amount_minor' => 3000, 'keep_credit' => true]), 'in advance');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-04']), 'a credit');
        $none = (string) $this->get("{$url}?vendor={$vendor->id}")->assertOk()->getContent();
        $this->assertStrictMarkup($none, 'no open bill');
        $this->assertPageSays($none, 'No open bill', 'It holds $50.00 of yours');
        $page = (string) $this->get(BillLinks::to($rest))->getContent();
        $this->assertPageSays($page, 'Using it is not available', 'Keyline Parts Supply holds $30.00 of yours.');

        $bill = $this->bill(9000, '2027-05-07');
        $this->assertStringContainsString(e(route('expenses.bills.credits.use', ['vendor' => $vendor->id])), (string) $this->get(BillLinks::to($rest))->getContent());
        $html = (string) $this->get("{$url}?vendor={$vendor->id}")->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'use a credit');
        $this->assertPageSays($html, 'From Vendor credit 1, May 4, 2027 20.00', 'From Bill payment 1, May 6, 2027 30.00', 'Credit on May 10, 2027 50.00', '$40.00 of Bill 1 is still owed after it.');
        $form = ['key' => md5('used')] + $this->formFields($html);
        $this->assertSame('50.00', $form['apply'][$bill->id]);

        foreach ([
            'no vendor' => [['vendor' => ''], ['u-vendor']],
            'no date' => [['date' => 'soon'], ['u-date']],
            'nothing used' => [['apply' => [$bill->id => '']], ["a-{$bill->id}"]],
            'more than the credit' => [['apply' => [$bill->id => '50.01']], ["a-{$bill->id}"]],
            'more than the bill' => [['apply' => [$bill->id => '95.00']], ["a-{$bill->id}"]],
            'no amount' => [['apply' => [$bill->id => 'x']], ["a-{$bill->id}"]],
        ] as $what => [$sent, $at]) {
            $said = $this->refusedAt($url, ['action' => 'use'] + $sent + $form, $what);
            $this->assertSame($at, array_keys($said), $what.': '.json_encode($said));
        }

        // $45.00: the older credit whole, then the payment's rest.
        $sent = ['action' => 'use', 'apply' => [$bill->id => '45.00']] + $form;
        $this->post($url, $sent)->assertRedirect(route('expenses.bills.show', $bill));
        $page = (string) $this->get(route('expenses.bills.show', $bill))->getContent();
        $this->assertStrictMarkup($page, 'the bill it was used on');
        $this->assertPageSays($page, '$45.00 of credit was used on Bill 1', 'Take off $20.00 of Vendor credit 1', 'Take off $25.00 of Bill payment 1');
        $rows = $this->rowsWritten();
        $this->post($url, $sent)->assertRedirect(route('expenses.bills.show', $bill));
        $this->assertSame($rows, $this->rowsWritten());
        $this->assertSame([0, 500, 4500], [$this->left($credit), $this->left($rest), $this->owed($bill)]);

        // Taking one off again.
        $use = BillApplication::query()->where('from_type', 'payment')->sole();
        $off = route('expenses.bills.take-off', $use);
        $this->assertPageSays((string) $this->get($off)->assertOk()->getContent(), 'Take $25.00 off Bill 1', 'From Bill payment 1', 'Nothing posts.');

        foreach (['no reason' => [['reason' => ''], ['t-reason']], 'no date' => [['date' => 'x', 'reason' => ''], ['t-date', 't-reason']], 'before it was put on' => [['date' => '2027-05-09'], ['t-date']], 'a long reason' => [['reason' => str_repeat('r', 501)], ['t-reason']]] as $what => [$sent, $at]) {
            $said = $this->refusedAt($off, $sent + ['date' => '2027-05-10', 'reason' => 'Wrong bill', 'key' => md5('off')], $what);
            $this->assertEqualsCanonicalizing($at, array_keys($said), $what.': '.json_encode($said));
        }

        $question = (string) $this->post($off, ['date' => '2027-05-10', 'reason' => 'Wrong bill', 'key' => md5('off')])->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'its question');
        $this->assertPageSays($question, 'Take $25.00 off Bill 1?', 'Bill 1 is owed $25.00 more from May 10, 2027.', 'Nothing posts to the books');
        $this->assertSame('Wrong bill', $this->formFields((string) $this->post($off, ['step' => 'edit'] + $this->formFields($question))->assertOk()->getContent())['reason']);
        $this->answerThe($off, $question)->assertRedirect(route('expenses.bills.show', $bill));
        $rows = $this->rowsWritten();
        $this->answerThe($off, $question)->assertRedirect(route('expenses.bills.show', $bill));
        $this->assertSame($rows, $this->rowsWritten());
        $this->assertSame([3000, 7000], [$this->left($rest), $this->owed($bill)]);
        $this->assertPageSays((string) $this->get(BillLinks::to($rest))->getContent(), 'Taken off: Wrong bill', 'A minus was released');
        // Off already, it leads to its bill; what took it off is no use of its own.
        $this->get($off)->assertRedirect(route('expenses.bills.show', $bill));
        $this->get(route('expenses.bills.take-off', BillApplication::query()->whereNotNull('releases_application_id')->sole()))->assertNotFound();
        $this->get(route('expenses.bills.take-off', 99))->assertNotFound();
        $this->assertTheBooksCheck('after a use taken off');
    }

    public function test_what_a_vendor_paid_back_of_its_credits(): void
    {
        $url = route('expenses.bills.refunds.store');
        $vendor = $this->vendor();
        $this->assertPageSays((string) $this->get("{$url}?vendor={$vendor->id}")->assertOk()->getContent(), 'No credit to refund', 'is a vendor refund');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-04', 'memo' => 'Rebate']), 'a credit');
        $rest = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'amount_minor' => 3000, 'keep_credit' => true]), 'in advance');
        $empty = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($empty, 'no vendor yet');
        $this->assertStringContainsString('id="f-vendor"', $empty);
        $this->assertSame((string) $vendor->id, $this->updateForm($url, ['vendor' => (string) $vendor->id] + $this->formFields($empty))['vendor']);
        $html = (string) $this->get("{$url}?vendor={$vendor->id}")->assertOk()->getContent();
        $this->assertPageSays($html, 'Up to $50.00.', 'Keyline Parts Supply\'s credit on May 10, 2027 50.00');
        $form = ['key' => md5('refunded')] + $this->formFields($html);
        $this->assertSame('50.00', $form['amount']);

        foreach ([
            'no vendor' => [['vendor' => ''], ['f-vendor']],
            'no amount' => [['amount' => ''], ['f-amount']],
            'more than is held' => [['amount' => '50.01'], ['f-amount']],
            'no date' => [['date' => 'soon'], ['f-date']],
            'no account' => [['account' => ''], ['f-account']],
            'no such method' => [['method' => 'barter'], ['f-method']],
            'long texts' => [['reference' => str_repeat('r', 101), 'memo' => str_repeat('m', 501)], ['f-ref', 'f-memo']],
        ] as $what => [$sent, $at]) {
            $said = $this->refusedAt($url, $sent + $form, $what);
            $this->assertEqualsCanonicalizing($at, array_keys($said), $what.': '.json_encode($said));
        }

        $question = $this->askThe($url, ['amount' => '35.00'] + $form);
        $this->assertPageSays($question, 'Record this refund?', 'It pays back $20.00 of Vendor credit 1 and $15.00 of Bill payment 1.', 'both up by $35.00');
        $this->recordTwice($url, ['amount' => '35.00'] + $form)->assertRedirect(route('expenses.bills.refunds.show', 1));
        $this->assertSame([1, 0, 1500], [VendorCreditRefund::query()->count(), $this->left($credit), $this->left($rest)]);
        $page = (string) $this->get(route('expenses.bills.refunds.show', 1))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the refund');
        $this->assertSame([['Vendor credit 1, Rebate', '20.00'], ['Bill payment 1', '15.00']], $this->tableRows($page, 'The credit it paid back'));
        $this->assertPageSays((string) $this->get(BillLinks::to($rest))->getContent(), 'Paid back to you', 'Refunded 15.00', 'Left as credit 15.00');

        // While it stands, neither it drew from is voided: said on the page and at the form, the refund linked.
        $before = $this->rowsWritten();

        foreach ([$credit, $rest] as $source) {
            $page = (string) $this->get(BillLinks::to($source))->assertOk()->getContent();
            $this->assertStringContainsString('<a class="entry-no" href="'.route('expenses.bills.refunds.show', 1).'">Credit refund 1</a>', $page);
            $refused = (string) $this->post(BillLinks::to($source).'/void', ['date' => '2027-05-10', 'reason' => 'Wrong', 'key' => md5('v')])->assertStatus(422)->getContent();
            $this->assertStrictMarkup($refused, $source->label());
            $this->assertStringContainsString('<a class="entry-no" href="'.route('expenses.bills.refunds.show', 1).'">Credit refund 1</a>', $refused);
        }

        $this->assertSame($before, $this->rowsWritten());

        // Its own void: no copy, and the credit is there again.
        $void = route('expenses.bills.refunds.void', 1);
        $html = (string) $this->get("{$void}?copy=1")->assertOk()->getContent();
        $this->assertStringNotContainsString('Void and copy', $html);
        $this->voidThroughThePages($void, '2027-05-10', 'Not theirs', md5('void refund'))->assertRedirect(route('expenses.bills.refunds.show', 1));
        $page = (string) $this->get(route('expenses.bills.refunds.show', 1))->getContent();
        $this->assertPageSays($page, 'Credit refund 1 was voided', 'Not theirs. Credit refund 1 keeps its number; it counts nothing.', 'Voided on May 10, 2027 by');
        $this->assertSame([2000, 3000], [$this->left($credit), $this->left($rest)]);
        $this->assertPageSays((string) $this->get(BillLinks::to($rest))->getContent(), 'Paid back to you, then voided on May 10, 2027');
        $this->get($void)->assertRedirect(route('expenses.bills.refunds.show', 1));
        $this->assertTheBooksCheck('after a refund and its void');
    }

    public function test_a_payment_and_a_credit_are_voided_and_copied(): void
    {
        [$first, $second] = [$this->bill(5000), $this->bill(3000)];
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-08', 'amount_minor' => 7000, 'keep_credit' => true, 'reference' => '1210', 'memo' => 'By post'], [[$first, 5000]]), 'a payment');
        $this->useOn($payment, $second, 500, 'used');
        $void = route('expenses.bills.payments.void', $payment);

        foreach (['no reason' => [['reason' => ''], ['v-reason']], 'before it' => [['date' => '2027-05-07'], ['v-date']], 'before its use' => [['date' => '2027-05-09'], ['v-date']], 'no date' => [['date' => 'x'], ['v-date']]] as $what => [$sent, $at]) {
            $said = $this->refusedAt($void, $sent + ['date' => '2027-05-10', 'reason' => 'Wrong account', 'key' => md5('v')], $what);
            $this->assertSame($at, array_keys($said), $what.': '.json_encode($said));
        }

        $question = (string) $this->post($void, ['date' => '2027-05-10', 'reason' => 'Wrong account', 'key' => md5('v'), 'copy' => '1'])->assertOk()->getContent();
        $this->assertPageSays($question, 'which is owed again from May 10, 2027: $50.00 on Bill 1 and $5.00 on Bill 2.', 'The $15.00 left of it is no longer credit with Keyline Parts Supply.', 'Then the payment form opens, filled from Bill payment 1 and dated May 10, 2027, ready to correct.');
        $this->voidThroughThePages($void, '2027-05-10', 'Wrong account', md5('v'), true)->assertRedirect(route('expenses.bills.payments.create', ['copy' => $payment->id]));
        $this->assertSame([1, 5000, 3000, 0], [DocumentVoid::query()->count(), $this->owed($first), $this->owed($second), $this->left($payment)]);

        // The copy: what its own form paid, the rest ticked, and its number, which is not "used already".
        $url = route('expenses.bills.payments.store');
        $html = (string) $this->get("{$url}?copy={$payment->id}")->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'a payment\'s copy');
        $this->assertPageSays($html, 'Copied from Bill payment 1,', 'the copy is a new payment with a new number.', 'What it was put on is owed again from May 10, 2027, so the copy is dated then.');
        $form = $this->formFields($html);
        $this->assertSame(['70.00', '2027-05-10', '1210', 'By post', '1', '50.00', ''], [$form['amount'], $form['date'], $form['reference'], $form['memo'], $form['keep'], $form['apply'][$first->id], $form['apply'][$second->id] ?? '']);
        $form['account'] = (string) $this->accountId('1020');
        $this->assertStringNotContainsString('used on', $this->askThe($url, $form));
        $this->recordTwice($url, $form)->assertRedirect(route('expenses.bills.payments.show', 2));
        $this->assertSame($payment->id, BillPayment::query()->findOrFail(2)->copied_from_bill_payment_id);
        $this->assertPageSays((string) $this->get(BillLinks::to($payment))->getContent(), 'It was copied to Bill payment 2.', 'Released by the void', 'Credit after the void 0.00', 'Void', 'Reversed by');
        $this->assertPageSays((string) $this->get(route('expenses.bills.payments.show', 2))->getContent(), 'A copy. Made by "Void and copy" from Bill payment 1, which is void.', 'Copied from Bill payment 1');
        $this->get("{$url}?copy=2")->assertRedirect(route('expenses.bills.payments.show', 2));
        // A second copy, once the bills are paid: nothing goes on them unseen, and all of it is left over.
        $html = (string) $this->get("{$url}?copy={$payment->id}")->assertOk()->getContent();
        $this->assertPageSays($html, 'Applied to bills 0.00', 'Left over 70.00');
        $this->assertStringNotContainsString('apply[1]', $html);
        $this->get("{$url}?copy=99")->assertNotFound();

        // A credit, with its receipt.
        $credit = $this->recordCredit($this->creditForm(['vendor_bill_id' => $second->id, 'number' => 'KC-9', 'memo' => 'Back']), 'a credit');
        app(Receipts::class)->attach($credit, 'KC-9.pdf', $this->receiptPdf(), md5('its receipt'));
        $credits = route('expenses.bills.credits.store');
        $this->voidThroughThePages(route('expenses.bills.credits.void', $credit), '2027-05-10', 'Wrong lines', md5('vc'), true)->assertRedirect(route('expenses.bills.credits.create', ['copy' => $credit->id]));
        $html = (string) $this->get("{$credits}?copy={$credit->id}")->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'a credit\'s copy');
        $this->assertPageSays($html, 'Copied from Vendor credit 1,', 'Receipts of Vendor credit 1 to keep with the copy too', 'KC-9.pdf');
        $form = $this->formFields($html);
        $this->assertSame(['KC-9', '20.00', (string) $second->id, 'Back'], [$form['number'], $form['amount'], $form['bill'], $form['memo']]);
        $this->assertPageSays($this->askThe($credits, $form), 'It keeps this receipt of Vendor credit 1 too: KC-9.pdf.');
        $this->recordTwice($credits, $form)->assertRedirect(route('expenses.bills.credits.show', 2));
        $this->assertSame([$credit->id, 1], [VendorCredit::query()->findOrFail(2)->copied_from_vendor_credit_id, Receipts::of(VendorCredit::query()->findOrFail(2))->count()]);
        $page = (string) $this->get(BillLinks::to($credit))->getContent();
        $this->assertStrictMarkup($page, 'the void credit');
        $this->assertPageSays($page, 'It was copied to Vendor credit 2.', 'Wrong lines.', 'Released by the void');
        $this->get("{$credits}?copy=2")->assertRedirect(route('expenses.bills.credits.show', 2));
        $this->assertTheBooksCheck('after two voids and their copies');
    }

    public function test_a_carried_in_credit_is_used_and_refunded_but_never_voided(): void
    {
        $credit = $this->carryInACredit();
        $page = (string) $this->get(BillLinks::to($credit))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'a carried-in credit');
        $this->assertPageSays($page, 'Carried in', 'Credit left', 'Amount carried in 20.00', 'A carried-in credit is from before the start date', 'Using it is not available');
        $this->assertStringNotContainsString('/void', $page);
        $this->assertStringNotContainsString('Posted as', $page);
        $this->get(route('expenses.bills.credits.void', $credit))->assertNotFound();
        $this->post(route('expenses.bills.credits.void.store', $credit), ['step' => 'confirm', 'date' => '2027-05-10', 'reason' => 'No', 'key' => md5('no')])->assertNotFound();
        $this->get(route('expenses.bills.credits.create', ['copy' => $credit->id]))->assertRedirect(BillLinks::to($credit));
        // It is linked from where it was carried in.
        $this->assertStringContainsString(BillLinks::to($credit), (string) $this->get(route('bills-settings.carry-in'))->getContent());

        // A carried-in bill is paid and credited, and offers no void.
        $bill = $this->carryInABill();
        $page = (string) $this->get(BillLinks::to($bill))->assertOk()->getContent();
        $this->assertPageSays($page, 'Paying, crediting, correcting', 'Record a payment', 'Record a vendor credit');
        $this->assertStringNotContainsString('/void', $page);
        $this->useOn($credit, $bill, 2000, 'used');
        $page = (string) $this->get(BillLinks::to($bill))->getContent();
        $this->assertStringContainsString('<a class="entry-no" href="'.BillLinks::to($credit).'">Vendor credit 1</a>', $page);
    }

    public function test_before_bills_start_every_form_leads_to_the_setting(): void
    {
        $this->migrateFreshOnTheSelectedEngine();
        $this->startExpenseBooks();
        $vendor = (string) $this->vendor()->id;

        foreach (['payments.store' => ['vendor' => $vendor, 'amount' => '5.00'], 'payments.run.store' => ['pay' => [1 => '1']], 'credits.store' => $this->typedCredit(), 'credits.use.store' => ['action' => 'use', 'vendor' => $vendor, 'apply' => [1 => '5.00']], 'refunds.store' => ['vendor' => $vendor, 'amount' => '5.00']] as $name => $form) {
            $url = route("expenses.bills.{$name}");
            $this->assertPageSays((string) $this->get($url)->assertOk()->getContent(), 'Bills have no start date yet');
            $said = $this->refusedAt($url, $form, $name);
            $this->assertStringContainsString('Bills have no start date yet', implode(' ', $said), $name);
        }

    }

    public function test_the_payments_csv_is_offered_once_there_is_one(): void
    {
        $bill = $this->bill(5000);
        $list = route('expenses.bills');
        $this->assertStringNotContainsString('format=payments', (string) $this->get($list)->getContent());
        // A bill paid from the start: its CSV is of the bills, not the payments.
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-08', 'amount_minor' => 7000, 'keep_credit' => true, 'reference' => '1210'], [[$bill, 5000]]), 'a payment');
        $void = $this->payBills($this->billPaymentForm(['amount_minor' => 100, 'keep_credit' => true, 'reference' => null]), 'void');
        $this->voidIt($void);
        $html = (string) $this->get($list)->getContent();
        $this->assertStringContainsString('href="'.route('expenses.bills', ['format' => 'payments']).'">Download payments</a>', $html);
        $csv = fn (array $query): array => array_map(str_getcsv(...), array_filter(explode("\n", trim(str_replace("\r", '', $this->get(route('expenses.bills', ['format' => 'payments'] + $query))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="bill-payments-on-2027-05-10.csv"')->getContent())))));
        $rows = $csv([]);
        $this->assertSame([$payment->label(), 'Bill 1'], [$rows[1][1], $rows[1][7]]);
        $this->assertCount(3, $rows, 'its bill, and its rest');
        $this->assertCount(4, $csv(['void' => '1']));
        $this->assertCount(1, $csv(['from' => '2027-05-09']));
        $this->assertCount(3, $csv(['to' => '2027-05-08', 'status' => 'open']));
        $this->get(route('expenses.bills', ['format' => 'payments', 'from' => 'soon']))->assertStatus(422);
        // The same dates go with the link.
        $this->assertStringContainsString(e(route('expenses.bills', ['from' => '2027-05-01', 'format' => 'payments'])), (string) $this->get(route('expenses.bills', ['from' => '2027-05-01', 'status' => 'open']))->getContent());
        // The list's own buttons.
        $this->assertPageSays($html, 'New bill', 'Record bill payments', 'Record a vendor credit');
    }

    public function test_the_payments_csv_is_there_when_no_bill_is(): void
    {
        $this->payBills($this->billPaymentForm(['amount_minor' => 100, 'keep_credit' => true]), 'in advance');
        $this->assertStringContainsString('Left as a credit', (string) $this->get(route('expenses.bills', ['format' => 'payments']))->assertOk()->getContent());
        $this->assertPageSays((string) $this->get(route('expenses.bills'))->assertOk()->getContent(), 'No bills yet');
    }

    public function test_every_reason_these_pages_are_refused_for_has_its_words_and_place(): void
    {
        // The reasons as the services' own code names them, so a new one fails here until it has a place.
        $named = static function (string ...$files): array {
            $reasons = [];

            foreach ($files as $file) {
                preg_match_all('/Reasons::([A-Z_]+)/', (string) file_get_contents(app_path("{$file}.php")), $found);
                array_push($reasons, ...array_map(static fn (string $name): string => constant(Reasons::class."::{$name}"), $found[1]));
            }

            return array_values(array_unique($reasons));
        };
        $forms = ['Bills/BillSettlementForms'];
        // A credit's vendor is not one of a payment's own sources, and the other way about.
        $lists = [
            'payment' => [SettlementWords::PAYMENT, $named('Bills/BillPayments', ...$forms), [Reasons::CREDIT_OTHER_VENDOR]],
            'run' => [SettlementWords::RUN, $named('Bills/BillPaymentRuns', ...$forms), [Reasons::CREDIT_OTHER_VENDOR]],
            'credit' => [SettlementWords::CREDIT, $named('Bills/VendorCredits', 'Bills/BillAccounts', ...$forms), [Reasons::CREDIT_OTHER_VENDOR, Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE, Reasons::APPLICATION_OVER_OPEN_BALANCE]],
            'refund' => [SettlementWords::REFUND, $named('Bills/VendorCreditRefunds', ...$forms), [Reasons::BILL_OTHER_VENDOR, Reasons::BILL_VOID, Reasons::APPLICATION_OVER_OPEN_BALANCE]],
            'use' => [SettlementWords::USED + SettlementWords::TAKE_OFF, $named('Bills/CreditUses', ...$forms), []],
        ];

        foreach ($lists as $what => [$words, $reasons, $besides]) {
            $this->assertGreaterThan(5, count($reasons));
            $this->assertSame([], array_values(array_diff($reasons, array_keys($words), $besides)), "a reason a {$what} is refused for has no place on its form");
        }
    }

    public function test_the_open_bills_of_a_run_are_by_vendor_then_due_date_with_their_status(): void
    {
        $bea = $this->newVendor('Bea');
        app(Vendors::class)->setTerms($bea, 1);
        [$later, $overdue, $part] = [$this->bill(1000), $this->bill(2000, '2027-05-02', $bea), $this->bill(3000, vendor: $bea)];
        $this->payBills($this->billPaymentForm(['contact_id' => $bea->id, 'amount_minor' => 500], [[$part, 500]]), 'part');
        $rows = app(BillPaymentRuns::class)->openBills('2027-05-10');
        $this->assertSame([[$overdue->id, 'Bea', 2000, 'overdue'], [$part->id, 'Bea', 2500, 'overdue'], [$later->id, 'Keyline Parts Supply', 1000, 'open']], array_map(static fn (array $row): array => [$row['bill']->id, $row['contact']->name, $row['owed'], $row['status']], $rows));
        $this->assertSame([], app(BillPaymentRuns::class)->recorded(md5('no run')));
    }
}
