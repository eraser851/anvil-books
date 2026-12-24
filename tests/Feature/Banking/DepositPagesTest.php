<?php

namespace Tests\Feature\Banking;

use App\Ledger\Lock;
use App\Models\BankLine;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\FinishesStatements;
use Tests\Support\MakesDeposits;
use Tests\Support\SendsBankForms;
use Tests\Support\WatchesWrites;
use Tests\TestCase;

/**
 * Deposits through their pages (DepositsController; mockups/books-0.9:
 * deposits, deposit-*, undeposited), and a customer's payment that waits for
 * one. The rules are DepositsTest's and UndepositedFundsTest's.
 */
class DepositPagesTest extends TestCase
{
    use FinishesStatements;
    use MakesDeposits;
    use RunsOnEngines;
    use SendsBankForms;
    use WatchesWrites;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
    }

    /** @return array<string, mixed> the new deposit's form as drawn */
    private function drawn(): array
    {
        return $this->formFields((string) $this->get(route('bank.deposits.create'))->assertOk()->getContent(), route('bank.deposits.store'));
    }

    /** @return array<string, mixed> one other line, as typed */
    private function other(string $code, string $amount, string $memo = ''): array
    {
        return ['lines' => [1 => ['account' => (string) $this->accountId($code), 'amount' => $amount, 'memo' => $memo]]];
    }

    public function test_a_deposit_with_a_fee_is_filled_in_asked_about_and_recorded_once(): void
    {
        [$older, $newer] = [$this->payment(33000, '2027-05-03'), $this->payment(21856, '2027-05-04')];
        $address = route('bank.deposits.store');
        $page = (string) $this->get(route('bank.deposits.create'))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the form');
        $this->assertSame(["Payment {$older->id}Westbrook Community Choir", "Payment {$newer->id}Westbrook Community Choir"], array_column($this->tableRows($page, 'Payments in Undeposited funds'), 1));
        $this->assertPageSays($page, 'Ticked 548.56', 'Deposit, as the bank will show it 548.56');
        $form = $this->formFields($page, $address);
        $this->assertSame(['2027-05-10', (string) $this->accountId('1010')], [$form['date'], $form['account']]);
        $form = array_replace($form, $this->other('6030', '-3.00', 'Kept by the bank'));
        $before = $this->digestOfTheBank();

        $writes = $this->writesOf(function () use ($address, &$form, &$question): void {
            $page = (string) $this->post($address, $form + ['action' => 'totals'])->assertOk()->getContent();
            $this->assertPageSays($page, 'Payments 548.56', 'Other lines −3.00', 'Deposit, as the bank will show it 545.56');
            $form = $this->formFields($page, $address);
            $question = (string) $this->post($address, $form + ['action' => 'record'])->assertOk()->assertSee('Record this deposit?')->getContent();
        });
        $this->assertSame([], $writes, 'a question writes nothing and locks nothing');
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($question, 'May 10, 2027', '1010 Checking', '$545.56', "Payments {$older->id} and {$newer->id}", '1050 Undeposited funds', 'What they paid does not change.');
        $answer = $this->formFields($question, $address);
        $this->assertEquals($form, $this->formFields((string) $this->post($address, $answer + ['step' => 'edit'])->assertOk()->getContent(), $address), 'going back keeps what was typed');

        $done = $this->post($address, $answer + ['step' => 'confirm']);
        $deposit = Deposit::query()->sole();
        $done->assertRedirect(route('bank.deposits.show', $deposit));
        $page = (string) $this->followRedirects($done)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the deposit');
        $this->assertPageSays($page, 'Deposit 1 was recorded', 'May 10, 2027', '1010 Checking', '$545.56', "Payment {$older->id}", 'Kept by the bank', '−3.00', 'Paid in, the payments and these 545.56', 'Recorded documents are final');
        $this->assertSame([54556, 2], [$deposit->amount_minor, $deposit->lines()->whereNotNull('customer_payment_id')->count()]);
        $this->assertNotSame($before, $after = $this->digestOfTheBank());

        $this->followRedirects($this->post($address, $answer + ['step' => 'confirm']))->assertOk()->assertSee('This form was sent already');
        $this->assertSame($after, $this->digestOfTheBank(), 'sent twice, recorded once');
        $this->assertTheBooksHold();
    }

    public function test_a_deposit_needs_no_payments_and_lines_are_added_and_removed(): void
    {
        $address = route('bank.deposits.store');
        $page = (string) $this->get(route('bank.deposits.create'))->assertOk()->assertSee('None is waiting. A deposit needs no payments')->getContent();
        $form = array_replace($this->formFields($page, $address), $this->other('3010', '500.00', 'My own money'));
        $form = $this->formFields((string) $this->post($address, $form + ['action' => 'add'])->assertOk()->getContent(), $address);
        $this->assertGreaterThan(1, count($form['lines']));
        $form = $this->formFields((string) $this->post($address, $form + ['remove' => (string) array_key_last($form['lines'])])->assertOk()->getContent(), $address);
        $this->assertSame('500.00', $form['lines'][1]['amount']);
        $question = (string) $this->post($address, $form + ['action' => 'record'])->assertOk()->assertSee('No payments')->getContent();
        $this->post($address, $this->formFields($question, $address) + ['step' => 'confirm'])->assertRedirect();
        $this->assertSame(50000, Deposit::query()->sole()->amount_minor);
        $this->assertPageSays((string) $this->get(route('bank.deposits.show', 1))->getContent(), 'It holds', 'My own money', 'Paid in 500.00');
        $this->assertTheBooksHold();
    }

    public function test_each_refusal_is_said_at_its_field_and_writes_nothing(): void
    {
        $payment = $this->payment(10000, '2027-05-05');
        $form = $this->drawn();
        $this->travelTo('2027-06-02 12:00:00');
        app(Lock::class)->close('2027-04-30');
        $before = $this->digestOfTheBank();
        $long = str_repeat('x', 501);

        foreach ([
            'no date' => [['date' => 'soon'], ['d-date']],
            'before the payment' => [['date' => '2027-05-04'], ['d-date']],
            'in closed books' => [['date' => '2027-04-30'], ['d-date']],
            'no account' => [['account' => ''], ['d-into']],
            'not a bank or card account' => [['account' => (string) $this->accountId('6030')], ['d-into']],
            'a long memo' => [['memo' => $long], ['d-memo']],
            'nothing in it' => [['payments' => []], []],
            'a payment that is not there' => [['payments' => ['99']], []],
            'a payment sent as words' => [['payments' => ['every one']], []],
            'a line with no account' => [['lines' => [1 => ['account' => '', 'amount' => '5.00', 'memo' => '']]], ['l1-account']],
            'a line with no amount' => [$this->other('6030', 'some'), ['l1-amount']],
            'a fee larger than the payments' => [$this->other('6030', '-100.00'), []],
        ] as $what => [$change, $fields]) {
            foreach ([['action' => 'record'], ['step' => 'confirm']] as $send) {
                $writes = $this->writesOf(function () use ($form, $change, $send, &$html, $what): void {
                    $html = (string) $this->post(route('bank.deposits.store'), array_replace($form, $change) + $send)->assertStatus(422, $what)->assertSee('The deposit wasn\'t recorded.')->getContent();
                });
                // The question sends nothing; the answer opens its transaction, and is refused before any row is written.
                $this->assertSame([], array_values(array_diff($writes, isset($send['step']) ? ['begin'] : [])), $what);
                $this->assertStrictMarkup($html, $what);

                foreach ($fields as $field) {
                    $this->assertMatchesRegularExpression('~id="'.$field.'"[^>]*aria-invalid~', $html, "{$what}: {$field}");
                    $this->assertStringContainsString("href=\"#{$field}\"", $html, $what);
                }
            }
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertSame([$payment->id], CustomerPayment::query()->pluck('id')->all());
    }

    public function test_the_list_the_waiting_list_and_the_bank_page_say_the_same(): void
    {
        $this->assertPageSays((string) $this->get(route('bank.deposits'))->assertOk()->getContent(), '1050 Undeposited funds: 0.00, nothing waiting.', 'None yet.');
        $this->giveStart($this->startForm());
        $this->assertPageSays((string) $this->get(route('bank.undeposited'))->assertOk()->getContent(), 'Nothing is waiting', 'Every payment is paid in.');
        $this->assertPageSays((string) $this->get(route('bank'))->assertOk()->getContent(), 'Not paid in yet', 'Nothing is waiting: 1050 Undeposited funds is 0.00.');

        [$paidIn, $waits] = [$this->payment(33000), $this->payment(21856, '2027-05-04')];
        $deposit = $this->deposit($this->depositForm([$paidIn], [['6030', -300]]));
        [$line] = $this->bankLines([['2027-05-06', 32700, 'DEPOSIT']]);
        $this->makeMatch($this->matchForm([$line], [$this->lineOf($deposit)]));
        $this->returned($paidIn, '2027-05-07');
        $list = (string) $this->get(route('bank.deposits'))->assertOk()->getContent();
        $this->assertStrictMarkup($list, 'the list');
        $this->assertSame([
            ['Return 2', 'May 7, 2027', '1010 Checking', "Payment {$paidIn->id}, taken back by the bank", 'Matched', '−330.00'],
            ['Deposit 1', 'May 5, 2027', '1010 Checking', "Payment {$paidIn->id}, Van fuel and upkeep", 'Matched', '327.00'],
        ], $this->tableRows($list, 'Deposits and returns'));
        $this->assertPageSays($list, '1050 Undeposited funds: 218.56, 1 payment waiting.');

        $page = (string) $this->get(route('bank.undeposited'))->assertOk()->getContent();
        $this->assertSame([["Payment {$waits->id}Westbrook Community Choir", 'May 4, 2027', 'Check', '218.56']], $this->tableRows($page, 'Payments in Undeposited funds'));
        $this->assertSame([['1050 Undeposited funds', '218.56']], $this->tableRows($page, 'Payments in Undeposited funds', 'tfoot'));
        $this->assertPageSays((string) $this->get(route('bank'))->getContent(), '$218.56 in 1 payment, the oldest received May 4, 2027.');

        // What else was posted to the account is named, and the balance is all of it.
        $this->moneyLine('2027-05-08', 1000, '1050');
        $this->assertPageSays((string) $this->get(route('bank.undeposited'))->assertOk()->getContent(), 'Payments waiting, received by today 218.56', 'For the bank start tests', '1050 Undeposited funds 228.56');
    }

    private function lineOf(Deposit $deposit): LedgerLine
    {
        return LedgerLine::query()->where('entry_id', $deposit->entry_id)->where('account_id', $deposit->account_id)->sole();
    }

    public function test_a_deposit_is_voided_once_after_its_question(): void
    {
        $payments = [$this->payment(33000), $this->payment(21856)];
        $deposit = $this->deposit($this->depositForm($payments));
        $address = route('bank.deposits.void.store', $deposit);
        $this->assertPageSays((string) $this->get(route('bank.deposits.show', $deposit))->assertOk()->getContent(), 'Void Deposit 1');
        $writes = $this->writesOf(function () use ($deposit, &$question): void {
            $question = (string) $this->get(route('bank.deposits.void', $deposit))->assertOk()->getContent();
        });
        $this->assertSame([], $writes);
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($question, 'Void Deposit 1?', 'Payments 1 and 2 go back to Undeposited funds and can be paid in again.', 'A void is final.', 'The entry, line by line', '1050 Undeposited funds');
        $form = $this->formFields($question, $address);
        $this->assertSame('2027-05-10', $form['date']);
        $before = $this->digestOfTheBank();

        foreach ([[['reason' => ''], ['v-reason']], [['reason' => str_repeat('x', 501)], ['v-reason']], [['reason' => 'Twice', 'date' => '2027-05-04'], ['v-date']], [['reason' => '', 'date' => 'soon'], ['v-date', 'v-reason']]] as [$change, $fields]) {
            $writes = $this->writesOf(function () use ($address, $form, $change, &$html): void {
                $html = (string) $this->post($address, $change + $form)->assertStatus(422)->assertSee('Deposit 1 wasn\'t voided.')->getContent();
            });
            $this->assertSame([], array_values(array_diff($writes, ['begin'])), 'refused before any row is written');

            foreach ($fields as $field) {
                $this->assertMatchesRegularExpression('~id="'.$field.'"[^>]*aria-invalid~', $html);
            }
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $page = (string) $this->followRedirects($this->post($address, ['reason' => 'Entered twice'] + $form))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the voided deposit');
        $this->assertPageSays($page, 'Deposit 1 was voided', 'Voided on May 10, 2027 by', 'Entered twice.');
        $this->followRedirects($this->post($address, ['reason' => 'Entered twice'] + $form))->assertOk()->assertSee('This form was sent already');
        $this->assertSame(1, DocumentVoid::query()->count());
        $this->get(route('bank.deposits.void', $deposit))->assertRedirect(route('bank.deposits.show', $deposit));
        $this->followRedirects($this->post($address, ['key' => md5('another'), 'date' => '2027-05-09', 'reason' => 'Another']))->assertOk()->assertSee('void', false);
        $this->assertSame(1, DocumentVoid::query()->count());
        $this->assertCount(2, $this->tableRows((string) $this->get(route('bank.undeposited'))->getContent(), 'Payments in Undeposited funds'));
        $this->assertTheBooksHold();
    }

    public function test_a_deposit_the_bank_shows_or_that_came_back_says_why_it_cannot_be_voided(): void
    {
        $this->giveStart($this->startForm());
        $payment = $this->payment(33000);
        $deposit = $this->deposit($this->depositForm([$payment]));
        /** @var BankLine $line */
        [$line] = $this->bankLines([['2027-05-06', 33000, 'DEPOSIT']]);
        $match = $this->makeMatch($this->matchForm([$line], [$this->lineOf($deposit)]));
        $page = (string) $this->get(route('bank.deposits.show', $deposit))->assertOk()->getContent();
        $this->assertPageSays($page, 'Void is not available:', 'If the bank takes one of these payments back, record that from the bank\'s line');
        $this->assertStringContainsString(route('bank.matches.show', $match), $page);
        $this->assertStringNotContainsString(route('bank.deposits.void', $deposit).'"', $page);
        $this->assertPageSays($asked = (string) $this->get(route('bank.deposits.void', $deposit))->assertOk()->getContent(), 'It can\'t be voided now:');
        $this->assertStringNotContainsString('type="submit" class="button primary"', $asked);
        $before = $this->digestOfTheBank();
        $this->assertStrictMarkup((string) $this->post(route('bank.deposits.void.store', $deposit), ['key' => md5('no'), 'date' => '2027-05-10', 'reason' => 'Wrong'])->assertStatus(422)->getContent(), 'refused');
        $this->assertSame($before, $this->digestOfTheBank());

        $return = $this->returnOf($this->returned($payment, '2027-05-07'));
        $this->assertPageSays((string) $this->get(route('bank.deposits.show', $deposit))->getContent(), "Returned by the bank with Return {$return->id}");
        $page = (string) $this->get(route('bank.deposits.show', $return))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'a return');
        $this->assertPageSays($page, 'Taken back by the bank', 'Out of 1010 Checking', "Payment returned Payment {$payment->id}", 'A return is not voided');
        $this->post(route('bank.deposits.void.store', $return), ['key' => md5('no'), 'date' => '2027-05-10', 'reason' => 'Wrong'])->assertStatus(422);
        $this->assertSame(0, DB::table('voids')->where('document_type', 'deposit')->count());

        // Its entry, and the payment, open its page.
        $this->assertStringContainsString(route('bank.deposits.show', $deposit), (string) $this->get(route('journal.entry', LedgerEntry::query()->findOrFail($deposit->entry_id)))->getContent());
        $this->assertStringContainsString(route('bank.deposits.show', $return), (string) $this->get(route('sales.payment', $payment))->getContent());
    }

    public function test_a_customers_payment_can_wait_and_its_page_says_where_it_is(): void
    {
        $form = route('sales.payments.create');
        $page = (string) $this->get($form)->assertOk()->getContent();
        $this->assertPageSays($page, 'Received into', 'Choose Undeposited funds for a check or cash you will pay in later');
        preg_match('~<select id="p-account".*?</select>~s', $page, $select);
        preg_match_all('~<option value="(\d+)"~', $select[0], $offered);
        $funds = $this->accountId('1050');
        $this->assertStringContainsString('<optgroup label="Not paid in yet">', $select[0]);
        $this->assertContains((string) $funds, $offered[1]);
        $this->assertStringNotContainsString("value=\"{$funds}\" selected", $select[0], 'a bank account is still what it starts with');

        $sent = ['customer' => (string) $this->paymentForm()['contact_id'], 'date' => '2027-05-03', 'amount' => '330.00', 'method' => 'check', 'reference' => '2274', 'memo' => '', 'keep' => '1', 'shown_left' => '33000', 'key' => md5('waits'), 'action' => 'record'];

        // What the form offers is what it takes, account by account.
        foreach (DB::table('ledger_accounts')->whereNull('retired_at')->orderBy('id')->pluck('id') as $id) {
            $response = $this->post(route('sales.payments.store'), ['account' => (string) $id, 'date' => 'soon'] + $sent)->assertStatus(422);
            $refused = preg_match('~id="p-account"[^>]*aria-invalid~', (string) $response->getContent()) === 1;
            $this->assertSame(! in_array((string) $id, $offered[1], true), $refused, "account {$id}");
        }

        $this->post(route('sales.payments.store'), ['account' => (string) $funds] + $sent)->assertRedirect();
        $payment = CustomerPayment::query()->sole();
        $page = (string) $this->get(route('sales.payment', $payment))->assertOk()->getContent();
        $this->assertPageSays($page, 'Paid in Not yet. It waits in undeposited funds');
        $this->assertStringContainsString(route('bank.undeposited'), $page);
        $deposit = $this->deposit($this->depositForm([$payment]));
        $page = (string) $this->get(route('sales.payment', $payment))->assertOk()->getContent();
        $this->assertPageSays($page, 'Paid in with Deposit 1');
        $this->assertStringContainsString(route('bank.deposits.show', $deposit), $page);
    }
}
