<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\CustomerPayment;
use App\Models\DocumentVoid;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\FinishesStatements;
use Tests\Support\RecordsFromBankLines;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/** "The bank returned this payment" through its pages (ReturnsController; mockups/books-0.9, returned-*). The rules are ReturnedPaymentsTest's. */
class ReturnedPaymentPagesTest extends TestCase
{
    use FinishesStatements;
    use RecordsFromBankLines;
    use RunsOnEngines;
    use SendsBankForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    private function ask(BankLine $line, CustomerPayment $payment): string
    {
        $address = route('bank.returned', $line);
        $form = $this->formFields((string) $this->get($address)->assertOk()->getContent(), $address);
        $page = (string) $this->post($address, ['payment' => (string) $payment->id] + $form)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the question');

        return $page;
    }

    public function test_a_payment_that_waited_is_picked_asked_about_and_returned_once(): void
    {
        [$in, $back] = $this->bankLines([['2027-05-04', 10000, 'BRANCH DEPOSIT'], ['2027-05-07', -10000, 'RETURNED CHECK 8841']]);
        $payment = $this->payment();
        $other = $this->payment(9999);
        $deposit = $this->deposit($this->depositForm([$payment], fields: ['deposit_date' => '2027-05-04']));
        $this->makeMatch($this->matchForm([$in], [$this->lineOn($deposit->entry_id)]));
        $this->finishStatement('1010', '2027-05-05');
        $address = route('bank.returned', $back);
        $page = (string) $this->get($address)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'pick');
        $this->assertPageSays($page, "Payment {$payment->id}, Westbrook Community Choir", "Paid in with Deposit {$deposit->id}, on the statement reconciled through May 5, 2027.");
        $this->assertStringNotContainsString("Payment {$other->id}", $page);
        $before = $this->digestOfTheBank();
        $this->assertSame(1, substr_count((string) $this->post($address, ['attempt' => '0'])->assertStatus(422)->assertSee('Choose which payment the bank took back.')->getContent(), 'id="rp-0-error"'));
        $this->post($address, ['attempt' => '0', 'payment' => (string) $other->id])->assertStatus(422)->assertSee('Choose the payment of that amount.');
        $question = $this->ask($back, $payment);
        $this->assertPageSays($question, "Record that the bank returned Payment {$payment->id}?", 'Two entries: the void, then the return', 'The statement reconciled through May 5, 2027 stays finished and stays true');
        $this->assertCount(4, $this->tableRows($question, 'The lines it posts'));
        $this->assertSame($before, $this->digestOfTheBank());

        $answer = $this->formFields($question, $address);
        $this->post($address, $answer + ['step' => 'edit'])->assertOk()->assertSee('value="'.$payment->id.'" checked', false);
        $done = (string) $this->followRedirects($this->post($address, $answer + ['step' => 'confirm']))->assertOk()->getContent();
        $this->assertStrictMarkup($done, 'the payment after it');
        $match = BankMatch::query()->orderByDesc('id')->firstOrFail();
        $this->assertPageSays($done, 'The return is recorded and matched.', "Payment {$payment->id} is void from May 7, 2027.", 'Paid in with', "Deposit {$deposit->id}", 'Returned by the bank', 'with Return');
        $this->assertStringContainsString(route('bank.matches.show', $match), $done);
        $this->followRedirects($this->post($address, $answer + ['step' => 'confirm']))->assertOk()->assertSee('This form was sent already.');
        $this->assertSame([1, 2], [DocumentVoid::query()->count(), BankMatch::query()->count()]);
        $this->get($address)->assertRedirect(route('bank.matches.show', $match));
        $this->assertTheBooksHold();
    }

    public function test_a_payment_straight_into_the_bank_names_the_invoice_owed_again(): void
    {
        [$in, $back] = $this->bankLines([['2027-05-04', 4200, 'CHECK'], ['2027-05-07', -4200, 'RETURNED CHECK']]);
        $payment = CustomerPayment::query()->findOrFail($this->recordFrom($in, RecordAs::CustomerPayment)->document_id);
        $question = $this->ask($back, $payment);
        $this->assertPageSays($question, 'One entry: the void', 'What it paid is owed again: OLD-', 'by $42.00.');
        $address = route('bank.returned', $back);
        // Taken off on another page, the line is another attempt.
        $this->takeOff($this->makeMatch($this->matchForm([$back], [$this->moneyLine('2027-05-07', -4200)])));
        $before = $this->digestOfTheBank();
        $page = (string) $this->post($address, $this->formFields($question, $address) + ['step' => 'confirm'])->assertStatus(422)->assertSee('This line has changed since you opened the form')->getContent();
        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertSame('1', $this->formFields($page, $address)['attempt']);
        $this->followRedirects($this->post($address, $this->formFields($page, $address) + ['payment' => (string) $payment->id, 'step' => 'confirm']))->assertOk()->assertSee('is owed again.');
    }

    public function test_a_line_no_payment_fits_and_a_line_of_money_in(): void
    {
        [$out, $in] = $this->bankLines([['2027-05-07', -4200, 'RETURNED CHECK'], ['2027-05-07', 4200, 'DEPOSIT']]);
        $this->assertStrictMarkup((string) $this->get(route('bank.returned', $out))->assertOk()->assertSee('No payment of 42.00 stands.')->getContent(), 'none fits');
        $this->followRedirects($this->get(route('bank.returned', $in)))->assertOk()->assertSee('That line is money in.');
        $payment = $this->payment(4200);
        $before = $this->digestOfTheBank();
        $this->post(route('bank.returned.store', $out), ['payment' => (string) $payment->id, 'attempt' => '0'])->assertStatus(422)->assertSee('is in no deposit that stands');
        $this->post(route('bank.returned.store', $out), ['payment' => ['x'], 'attempt' => ['x']])->assertStatus(422);
        $this->assertSame($before, $this->digestOfTheBank());
    }
}
