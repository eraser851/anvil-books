<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Http\Banking\RecordWords;
use App\Invoicing\Settlements;
use App\Ledger\Lock;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * "Record as" through its pages (RecordingsController; mockups/books-0.9,
 * record-*): the seven forms, one question, what was recorded. The rules are
 * BankRecordingsTest's and each kind's own service's.
 */
class BankRecordPagesTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;
    use SendsBankForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    private function line(int $amount, string $date = '2027-05-04', string $words = 'NORTHGATE PARKING'): BankLine
    {
        return $this->bankLines([[$date, $amount, $words]])[0];
    }

    /** What a person types beside what the form starts with. @return array<string, mixed> */
    private function typed(RecordAs $kind, int $amount): array
    {
        $fields = $this->fieldsOf($kind, $amount);

        return match ($kind) {
            RecordAs::Expense, RecordAs::VendorRefund => ['vendor' => (string) $fields['contact_id'], 'vendor_shown' => (string) $fields['contact_id'], 'lines' => [1 => ['account' => (string) $this->accountId('5010'), 'amount' => self::typedCents(abs($amount)), 'memo' => '']]],
            RecordAs::Transfer => ['other' => (string) $this->accountId('1020')],
            RecordAs::SalesTaxPayment => ['vendor' => (string) $fields['contact_id'], 'tax_from' => '2027-01-01', 'tax_to' => '2027-03-31'],
            RecordAs::CustomerPayment, RecordAs::CustomerRefund => ['customer' => (string) $fields['contact_id']],
            RecordAs::Deposit => ['payments' => [(string) $fields['payments'][0]]],
        };
    }

    #[DataProvider('kinds')]
    public function test_each_kind_is_filled_in_asked_about_and_recorded_once(RecordAs $kind, int $amount): void
    {
        $line = $this->line($amount);
        $typed = $this->typed($kind, $amount);
        $address = route('bank.record', [$line, $kind->value]);
        $page = (string) $this->get($address)->assertOk()->assertSee('Record '.RecordWords::a($kind))->getContent();
        $this->assertStrictMarkup($page, $kind->value);
        $this->assertPageSays($page, 'The bank\'s line', 'NORTHGATE PARKING', '1010 Checking', '42.00', 'The amount and the account are the bank\'s line\'s and cannot be changed here.');
        $form = $typed + $this->formFields($page, $address);
        $this->assertSame(['2027-05-04', 'NORTHGATE PARKING', '0'], [$form['date'], $form['memo'], $form['attempt']]);
        $before = $this->digestOfTheBank();

        // The sums are the server's: the form drawn again keeps what was typed, and a customer's invoices are filled in.
        $page = (string) $this->post($address, $form + ['action' => 'totals'])->assertOk()->getContent();
        $this->assertStrictMarkup($page, "{$kind->value} drawn again");
        $form = $this->formFields($page, $address);
        $question = (string) $this->post($address, $form + ['action' => 'record'])->assertOk()->assertSee('and match it?')->getContent();
        $this->assertStrictMarkup($question, "{$kind->value} asked");
        $this->assertPageSays($question, 'It is matched to the bank\'s line of May 4, 2027, NORTHGATE PARKING, '.($amount < 0 ? '−' : '').'42.00, in the same step.', 'One entry, dated the bank\'s date', '1010 Checking');
        $this->assertSame($before, $this->digestOfTheBank(), 'a question writes nothing');

        $answer = $this->formFields($question, $address);
        $back = $this->formFields((string) $this->post($address, $answer + ['step' => 'edit'])->assertOk()->getContent(), $address);
        $this->assertEquals($form, $back, 'going back keeps what was typed');
        $done = (string) $this->followRedirects($this->post($address, $answer + ['step' => 'confirm']))->assertOk()->assertSee('is recorded and matched.')->getContent();
        $match = BankMatch::query()->sole();
        $document = $this->documentOf($match);
        $this->assertSame(['recorded', $amount], [$match->made, $this->lineOn($document->entry_id)->amount_minor]);
        // The question showed what was posted.
        foreach (DB::table('ledger_lines')->where('entry_id', $document->entry_id)->pluck('account_id') as $account) {
            $this->assertPageSays($question, (string) DB::table('ledger_accounts')->where('id', $account)->value('name'));
        }
        $this->assertSame(in_array($kind, [RecordAs::Expense, RecordAs::VendorRefund, RecordAs::Transfer], true), str_contains($done, 'Remember this?'));

        foreach (['step' => 'confirm', 'action' => 'record'] as $name => $value) {
            $this->followRedirects($this->post($address, $answer + [$name => $value]))->assertOk()->assertSee('This form was sent already.');
        }

        $this->assertSame(1, BankMatch::query()->count());
        $this->get($address)->assertRedirect(route('bank.matches.show', $match));
        $this->assertTheBooksHold();
    }

    public function test_a_payment_fills_the_oldest_invoice_and_keeps_the_rest_only_when_ticked(): void
    {
        $line = $this->line(10000);
        $address = route('bank.record', [$line, 'customer_payment']);
        $invoice = $this->owed(6000);
        $form = ['customer' => (string) $this->choir()->id] + $this->formFields((string) $this->get($address)->assertOk()->assertSee('Is this line several customers\' payments?', false)->getContent(), $address);
        $page = (string) $this->post($address, $form + ['action' => 'totals'])->assertOk()->getContent();
        $form = $this->formFields($page, $address);
        $this->assertSame('60.00', $form['apply'][$invoice->id]);
        $this->assertPageSays($page, 'Keep $40.00 as Westbrook Community Choir\'s credit');
        $refused = (string) $this->post($address, $form + ['action' => 'record'])->assertStatus(422)->getContent();
        $this->assertSame(1, substr_count($refused, 'id="p-keep-error"'));
        $this->assertPageSays((string) $this->post($address, $form + ['keep' => '1', 'action' => 'record'])->assertOk()->getContent(), 'It pays $60.00 of '.$invoice->number.'.', '$40.00 is kept as Westbrook Community Choir\'s credit.');
        $this->post($address, $form + ['keep' => '1', 'step' => 'confirm'])->assertRedirect();
        $this->assertSame([0, 4000], [app(Settlements::class)->openBalance(Invoice::query()->findOrFail($invoice->id), '2027-05-10'), app(Settlements::class)->creditOn($this->choir()->id, '2027-05-10')]);
    }

    /** @return array<string, array{RecordAs, int, array<string, mixed>, string, string}> */
    public static function refusedForms(): array
    {
        return [
            'an expense after the bank' => [RecordAs::Expense, -4200, ['date' => '2027-05-05'], 'x-date', 'The bank\'s line is of May 4, 2027. Give that date or an earlier one.'],
            'an expense with no account' => [RecordAs::Expense, -4200, ['lines' => [1 => ['account' => '', 'amount' => '42.00', 'memo' => '']]], 'l1-account', 'account'],
            'an expense not all placed' => [RecordAs::Expense, -4200, ['lines' => [1 => ['account' => '5010', 'amount' => '41.99', 'memo' => '']]], '', '0.01'],
            'an amount that can\'t be read' => [RecordAs::Expense, -4200, ['lines' => [1 => ['account' => '5010', 'amount' => 'lots', 'memo' => '']]], 'l1-amount', 'read'],
            'a refund with no vendor' => [RecordAs::VendorRefund, 4200, ['vendor' => ''], 'x-vendor', 'vendor'],
            'a transfer to nowhere' => [RecordAs::Transfer, -4200, ['other' => ''], 't-to', 'account'],
            'a transfer in from itself' => [RecordAs::Transfer, 4200, ['other' => '1010'], 't-from', 'account'],
            'a transfer after the bank' => [RecordAs::Transfer, -4200, ['date' => '2027-05-06'], 't-date', 'Give that date or an earlier one.'],
            'tax to nobody' => [RecordAs::SalesTaxPayment, -4200, ['vendor' => ''], 'x-vendor', 'agency'],
            'a payment from nobody' => [RecordAs::CustomerPayment, 4200, ['customer' => ''], 'p-customer', 'customer'],
            'a customer refund over the credit' => [RecordAs::CustomerRefund, -4200, ['date' => '2027-04-01'], 'r-amount', 'credit'],
            'a deposit of too little' => [RecordAs::Deposit, 4200, ['payments' => [], 'lines' => [1 => ['account' => '3020', 'amount' => '41.99', 'memo' => '']]], '', 'The bank\'s line is for $42.00'],
            'a deposit of nothing' => [RecordAs::Deposit, 4200, ['payments' => [], 'lines' => []], '', 'deposit'],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('refusedForms')]
    public function test_a_refusal_is_on_its_field_and_nothing_is_written(RecordAs $kind, int $amount, array $change, string $field, string $says): void
    {
        $line = $this->line($amount);
        $address = route('bank.record', [$line, $kind->value]);

        foreach ($change['lines'] ?? [] as $n => $row) {
            $change['lines'][$n]['account'] = $row['account'] === '' ? '' : (string) $this->accountId($row['account']);
        }

        if (($change['other'] ?? '') !== '') {
            $change['other'] = (string) $this->accountId($change['other']);
        }

        $form = $change + $this->typed($kind, $amount) + $this->formFields((string) $this->get($address)->assertOk()->getContent(), $address);
        $before = $this->digestOfTheBank();

        foreach ([['action' => 'record'], ['step' => 'confirm']] as $press) {
            $page = (string) $this->post($address, $form + $press)->assertStatus(422)->getContent();
            $this->assertStrictMarkup($page, $field);
            $this->assertPageSays($page, 'wasn\'t recorded.');
            $this->assertStringContainsString($says, html_entity_decode(strip_tags($page), ENT_QUOTES));
            $this->assertSame($field === '' ? 0 : 1, $field === '' ? 0 : substr_count($page, "id=\"{$field}-error\""), $field);
            // Every problem that is linked leads to something on the page.
            preg_match_all('~<li><a href="#([^"]+)"~', $page, $links);
            foreach ($links[1] as $id) {
                $this->assertSame(1, substr_count($page, "id=\"{$id}\""), "#{$id}");
            }
            $this->assertSame($before, $this->digestOfTheBank());
        }
    }

    public function test_a_line_changed_since_the_form_was_opened_is_read_again_with_what_was_typed(): void
    {
        $line = $this->line(-4200);
        $address = route('bank.record', [$line, 'expense']);
        $form = ['memo' => 'Typed by hand'] + $this->typed(RecordAs::Expense, -4200) + $this->formFields((string) $this->get($address)->getContent(), $address);
        $this->takeOff($this->makeMatch($this->matchForm([$line], [$this->moneyLine('2027-05-04', -4200)])));
        $page = (string) $this->post($address, $form + ['step' => 'confirm'])->assertStatus(422)->assertSee('This line has changed since you opened the form')->getContent();
        $again = $this->formFields($page, $address);
        $this->assertSame(['1', 'Typed by hand'], [$again['attempt'], $again['memo']]);
        $question = (string) $this->post($address, $again + ['action' => 'record'])->assertOk()->getContent();
        // The journal entry agrees with the line: recording it would put the same money in the books twice, and the question says so.
        $this->assertPageSays($question, 'Is it in the books already?', 'agrees with this line.');
        $this->assertStringContainsString(route('bank.match', [$this->accountId('1010'), 'line' => $line->id]), $question);
        $this->post($address, $this->formFields($question, $address) + ['step' => 'confirm'])->assertRedirect();
        $this->assertSame(2, BankMatch::query()->count());
    }

    public function test_a_line_in_closed_books_is_dated_the_first_open_day(): void
    {
        $this->giveStart($this->startForm(['start_date' => '2027-03-31'], '1020'), 'savings');
        [$line] = $this->bankLines([['2027-04-20', -4200, 'NORTHGATE PARKING']], '1020');
        app(Lock::class)->close('2027-04-30');
        $address = route('bank.record', [$line, 'expense']);
        $page = (string) $this->get($address)->assertOk()->getContent();
        $this->assertPageSays($page, 'The bank\'s line is dated April 20, 2027, in closed books.', 'The first day after the books\' closed date.');
        $form = $this->formFields($page, $address);
        $this->assertSame('2027-05-01', $form['date']);
        $form = $this->typed(RecordAs::Expense, -4200) + $form;
        $this->post($address, ['date' => '2027-05-02'] + $form + ['action' => 'record'])->assertStatus(422)->assertSee('Give the first open date, May 1, 2027.');
        $this->post($address, $form + ['step' => 'confirm'])->assertRedirect();
        $this->assertSame('2027-05-01', substr((string) Expense::query()->sole()->expense_date, 0, 10));
    }

    public function test_what_does_not_fit_the_line_goes_back_and_a_number_is_never_shown_whole(): void
    {
        $line = $this->line(-4200, words: 'TRANSFER 4000123412341234 OUT');
        $account = $this->accountId('1010');
        $this->followRedirects($this->get(route('bank.record', [$line, 'deposit'])))->assertOk()->assertSee('A deposit can&#039;t be recorded from', false);
        $this->post(route('bank.record.store', [$line, 'deposit']), ['step' => 'confirm'])->assertRedirect(route('bank.account', $account));
        $address = route('bank.record', [$line, 'transfer']);
        $page = (string) $this->get($address)->assertOk()->getContent();
        $this->assertStringNotContainsString('4000123412341234', $page);
        $this->assertSame('TRANSFER …1234 OUT', $this->formFields($page, $address)['memo']);
        $this->assertSame(0, BankMatch::query()->count());

        // Remembered, a rule has the words before the number, and no memo of its own.
        $this->post($address, ['other' => (string) $this->accountId('1020')] + $this->formFields($page, $address) + ['step' => 'confirm'])->assertRedirect();
        $remember = route('bank.rules.create', ['match' => BankMatch::query()->sole()->id]);
        $fields = $this->formFields((string) $this->get($remember)->assertOk()->getContent());
        $this->assertSame(['TRANSFER', ''], [$fields['text'], $fields['memo']]);
    }

    public function test_lines_are_added_and_taken_away_without_recording(): void
    {
        $line = $this->line(-4200);
        $address = route('bank.record', [$line, 'expense']);
        $form = $this->formFields((string) $this->get($address)->getContent(), $address);
        $two = $this->formFields((string) $this->post($address, $form + ['action' => 'add'])->assertOk()->getContent(), $address);
        $this->assertCount(2, $two['lines']);
        $this->assertCount(1, $this->formFields((string) $this->post($address, $two + ['remove' => '2'])->assertOk()->getContent(), $address)['lines']);
        $vendor = Contact::query()->whereNotNull('default_account_id')->where('is_vendor', true)->first();

        if ($vendor !== null) {
            $filled = $this->formFields((string) $this->post($address, ['vendor' => (string) $vendor->id] + $form + ['action' => 'totals'])->assertOk()->getContent(), $address);
            $this->assertSame((string) $vendor->default_account_id, $filled['lines'][1]['account']);
        }

        // Nothing sent that is not the form's shape is a fault.
        $this->post($address, ['lines' => 'x', 'vendor' => ['a'], 'attempt' => 'x', 'date' => ['y'], 'action' => 'record'])->assertStatus(422);
        $this->assertSame(0, BankMatch::query()->count());
    }
}
