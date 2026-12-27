<?php

namespace Tests\Feature\Bills;

use App\Bills\BillForms;
use App\Contacts\Contacts;
use App\Expenses\ExpenseForms;
use App\Expenses\Receipts;
use App\Expenses\Vendors;
use App\Http\Bills\BillWords;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsBills;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * The pages a bill is recorded and voided through (the bills plan's sections A
 * and C; mockups/books-0.11, BM275 to BM279): the form, what the server fills
 * in it, every refusal at its field with nothing written, the one question
 * before anything is recorded, and the void with its copy.
 */
class BillFormPagesTest extends TestCase
{
    use MakesReceiptFiles;
    use ReadsBookPages;
    use RecordsBills;
    use RunsOnEngines;
    use SendsExpenseForms;

    /**
     * A bill as its form sends it: $50.00 of parts from Keyline, dated May 10, 2027.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{0: string, 1: string, 2?: string}>  $lines  account code, amount, memo
     * @return array<string, mixed>
     */
    private function typed(array $fields = [], array $lines = [['5010', '50.00', 'Bushings']], string $key = 'a bill'): array
    {
        $vendor = (string) $this->vendor()->id;
        $rows = [];

        foreach ($lines as $index => $line) {
            $rows[$index + 1] = ['account' => $line[0] === '' ? '' : (string) $this->accountId($line[0]), 'amount' => $line[1], 'memo' => $line[2] ?? ''];
        }

        return $fields + ['key' => md5($key), 'vendor' => $vendor, 'vendor_shown' => $vendor, 'filled' => '', 'number' => 'K-100', 'amount' => '50.00', 'date' => '2027-05-10', 'due' => '2027-06-09', 'due_filled' => '', 'memo' => '', 'lines' => $rows];
    }

    /** @param array<string, mixed> $form */
    private function ask(array $form): TestResponse
    {
        return $this->post(route('expenses.bills.store'), ['action' => 'record'] + $form);
    }

    /** @param array<string, mixed> $form */
    private function recordIt(array $form, array $receipts = []): TestResponse
    {
        $question = (string) $this->ask($form)->assertOk()->assertSee('Record this bill?')->getContent();

        return $this->post(route('expenses.bills.store'), $this->formFields($question) + ['step' => 'confirm'] + ($receipts === [] ? [] : ['receipts' => $receipts]));
    }

    public function test_choosing_a_vendor_fills_the_first_line_and_the_due_date_until_they_are_typed_over(): void
    {
        $this->startBillBooks();
        app(Vendors::class)->setDefaultAccount($this->vendor(), $this->accountId('5010'));
        $before = $this->rowsWritten();
        $send = fn (array $form): array => $this->formFields((string) $this->post(route('expenses.bills.store'), $form)->assertOk()->getContent());

        // Empty, and for a vendor asked for in the address.
        $blank = $this->formFields((string) $this->get(route('expenses.bills.create'))->assertOk()->assertSee('Choose a vendor')->getContent());
        $this->assertSame(['', '2027-05-10', ''], [$blank['vendor'], $blank['date'], $blank['number']]);
        $form = $this->formFields((string) $this->get(route('expenses.bills.create', ['vendor' => $this->vendor()->id]))->assertOk()->getContent());
        $this->assertSame([(string) $this->vendor()->id, '2027-06-09', (string) $this->accountId('5010')], [$form['vendor'], $form['due'], $form['lines'][1]['account']]);

        // Chosen on the form, then Update totals: the line's account and the due date.
        $form = $send(['action' => 'totals', 'vendor' => (string) $this->vendor()->id, 'date' => '2027-05-04'] + $blank);
        $this->assertSame(['2027-06-03', (string) $this->accountId('5010')], [$form['due'], $form['lines'][1]['account']]);
        // Another bill date moves it; one typed over it stays, whatever the date.
        $form = $send(['action' => 'totals', 'date' => '2027-05-05'] + $form);
        $this->assertSame('2027-06-04', $form['due']);
        $form = $send(['action' => 'totals', 'due' => '2027-05-20'] + $form);
        $form = $send(['action' => 'totals', 'date' => '2027-05-06'] + $form);
        $this->assertSame('2027-05-20', $form['due']);

        // Lines are added and taken away, with everything else as typed.
        $added = $send(['action' => 'add'] + $form);
        $this->assertCount(2, $added['lines']);
        $this->assertCount(1, $send(['remove' => '2'] + $added)['lines']);
        $this->assertSame($before, $this->rowsWritten(), 'nothing is written before the question is answered');

        // What the two fields' help says.
        $html = (string) $this->post(route('expenses.bills.store'), ['action' => 'totals'] + $form)->getContent();
        $this->assertStrictMarkup($html, 'the form');
        $this->assertPageSays($html, 'Its default account, 5010 Parts used, starts the first line.', '30 days after the bill date, Keyline Parts Supply\'s terms. Type over it if the bill says another day.', 'Bills dated after it can be recorded.');
        $other = app(Contacts::class)->create(['name' => 'Tin Roof Signs', 'is_vendor' => true]);
        $this->assertPageSays((string) $this->get(route('expenses.bills.create', ['vendor' => $other->id]))->getContent(), 'It has no default account a bill can start with.', 'The bill date: Tin Roof Signs has no payment terms.');
        app(Vendors::class)->setTerms($other, 0);
        // An account an expense may start with and a bill may not is not filled in.
        app(Vendors::class)->setDefaultAccount($other, $this->accountId('2100'));
        $started = (string) $this->get(route('expenses.bills.create', ['vendor' => $other->id]))->getContent();
        $this->assertPageSays($started, 'The bill date, by Tin Roof Signs\'s terms.', 'It has no default account a bill can start with.');
        $this->assertSame('', $this->formFields($started)['lines'][1]['account']);
        // Nor offered: payables, and the bank and card accounts.
        preg_match('~<select id="l1-account".*?</select>~s', $started, $picker);
        $this->assertStringContainsString('5010 Parts used', $picker[0]);

        foreach (['2100', '1010', '2010', '1100'] as $code) {
            $this->assertStringNotContainsString(">{$code} ", $picker[0]);
        }
    }

    public function test_the_question_says_what_will_be_recorded_and_its_answer_records_it_once(): void
    {
        $this->startBillBooks();
        $before = $this->rowsWritten();
        $form = $this->typed(['amount' => '312.40', 'memo' => 'Strings and a winder'], [['5010', '187.40', 'Strings'], ['1500', '125.00', 'Winder']]);
        $question = (string) $this->ask($form)->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($question, 'Record this bill?', 'Vendor Keyline Parts Supply', 'The vendor\'s number K-100', 'Bill date May 10, 2027', 'Due date June 9, 2027', 'Amount $312.40', 'Memo Strings and a winder',
            'No money moves: its payment is recorded when you pay it.', 'It takes the next bill number when it is recorded.', 'It is recorded once and never edited: a mistake is corrected by voiding it, or by "Void and copy".',
            'It posts to the books on May 10, 2027: 2100 Accounts payable up by $312.40, Keyline Parts Supply named on every line.', 'Receipts', 'Back to the form, as typed');
        $this->assertSame([['1500 Tools and equipment', 'Keyline Parts Supply', '125.00', ''], ['5010 Parts used', 'Keyline Parts Supply', '187.40', ''], ['2100 Accounts payable', 'Keyline Parts Supply', '', '312.40']], $this->sortedLines($question));
        $this->assertSame($before, $this->rowsWritten(), 'a question writes nothing');

        // Back to the form: everything as typed.
        $back = $this->formFields((string) $this->post(route('expenses.bills.store'), ['step' => 'edit'] + $this->formFields($question))->assertOk()->getContent());

        foreach ($form as $name => $value) {
            $this->assertEquals($value, $back[$name] ?? null, $name);
        }

        // Its answer, with a receipt.
        $answer = $this->formFields($question) + ['step' => 'confirm'];
        $response = $this->post(route('expenses.bills.store'), $answer + ['receipts' => [self::upload(['name' => 'K-100.pdf', 'bytes' => $this->receiptPdf()])]]);
        $bill = VendorBill::query()->sole();
        $response->assertRedirect(route('expenses.bills.show', $bill));
        $this->assertSame([$this->vendor()->id, 'K-100', 31240, 'Strings and a winder', md5('a bill')], [$bill->contact_id, $bill->number, $bill->total_minor, $bill->memo, $bill->request_key]);
        $page = (string) $this->get(route('expenses.bills.show', $bill))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the bill just recorded');
        $this->assertPageSays($page, 'Bill 1 was recorded', 'K-100.pdf', '1500 Tools and equipment is an asset: this line is not an expense.');
        $after = $this->rowsWritten();

        // Sent twice: the first bill answers, and nothing more is written.
        $this->post(route('expenses.bills.store'), $answer)->assertRedirect(route('expenses.bills.show', $bill));
        $this->assertSame($after, $this->rowsWritten());
        $this->assertPageSays((string) $this->get(route('expenses.bills.show', $bill))->getContent(), 'already');
        $this->assertTheBooksCheck('after the pages recorded a bill');
    }

    /** The question's entry, debits first. @return list<list<string>> */
    private function sortedLines(string $question): array
    {
        $rows = $this->tableRows($question, 'The lines it posts');
        usort($rows, static fn (array $a, array $b): int => [$a[2] === '', $a[0]] <=> [$b[2] === '', $b[0]]);

        return $rows;
    }

    public function test_what_the_service_would_have_said_first_is_said_in_the_question(): void
    {
        $this->startBillBooks();
        $contact = app(Contacts::class)->create(['name' => 'Tin Roof Signs', 'is_customer' => true]);
        $this->recordBill($this->billForm(['number' => 'K-100']), 'the first');

        foreach ([
            'Tin Roof Signs is marked a vendor when it is recorded.' => $this->typed(['vendor' => (string) $contact->id, 'vendor_shown' => (string) $contact->id]),
            'Bill 1 from Keyline Parts Supply has the number K-100 too: this is recorded as another bill.' => $this->typed(['another' => '1']),
        ] as $notice => $form) {
            $this->assertPageSays((string) $this->ask($form)->assertOk()->getContent(), 'It is recorded once and never edited', $notice.' It posts to the books on May 10, 2027');
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: array<string, string|null>, 2: list<string>}> the form, what is said at each field (null: that something is), and what the page says */
    private function refusals(): iterable
    {
        yield 'no vendor' => [$this->typed(['vendor' => '', 'vendor_shown' => '']), ['b-vendor' => 'Choose the vendor the bill is from.'], []];
        yield 'no such vendor' => [$this->typed(['vendor' => '9999', 'vendor_shown' => '9999']), ['b-vendor' => 'The vendor chosen is not among the contacts.'], []];
        yield 'a date that is not one' => [$this->typed(['date' => '2027-05-32']), ['b-date' => 'Enter the date as a whole date, such as 2027-10-06.'], []];
        yield 'a due date that is not one' => [$this->typed(['due' => 'soon']), ['b-due' => 'Enter the due date as a whole date, such as 2027-11-05, or leave it empty.'], []];
        yield 'due before its date' => [$this->typed(['due' => '2027-05-09']), ['b-due' => 'The due date, May 9, 2027, is before the bill\'s date, May 10, 2027.'], []];
        yield 'a long number' => [$this->typed(['number' => str_repeat('9', BillForms::NUMBER_LIMIT + 1)]), ['b-number' => null], []];
        yield 'a long memo' => [$this->typed(['memo' => str_repeat('m', 501)]), ['b-memo' => null], []];
        yield 'no amount' => [$this->typed(['amount' => '']), ['b-amount' => 'Enter the amount of the bill.'], []];
        yield 'a bill of nothing' => [$this->typed(['amount' => '0.00'], [['5010', '1.00'], ['5010', '-1.00']]), ['b-amount' => 'The amount of the bill must be above $0.00.'], []];
        yield 'an amount that is not one' => [$this->typed(['amount' => 'fifty']), ['b-amount' => null], []];
        yield 'too large' => [$this->typed(['amount' => '99999999999999.00'], [['5010', '99999999999999.00']]), ['b-amount' => null, 'l1-amount' => null], []];
        yield 'no line' => [$this->typed([], [['', '', '']]), ['l1-account' => null], ['Choose what the bill is for.']];
        yield 'lines a cent short' => [$this->typed([], [['5010', '49.99']]), ['b-amount' => 'The lines are $0.01 short of the bill. Change a line, or the amount, so they agree.'], ['The lines are $0.01 short of this amount.']];
        yield 'lines over' => [$this->typed([], [['5010', '50.00'], ['6040', '2.00']]), ['b-amount' => 'The lines are $2.00 more than the bill. Change a line, or the amount, so they agree.'], ['The lines are $2.00 more than this amount.']];
        yield 'a line of nothing' => [$this->typed([], [['5010', '50.00'], ['6040', '0.00']]), ['l2-amount' => null], []];
        yield 'a line\'s amount that is not one' => [$this->typed([], [['5010', '50.00'], ['6040', 'x']]), ['l2-amount' => null], []];
        yield 'a line on no account' => [$this->typed([], [['5010', '25.00'], ['', '25.00']]), ['l2-account' => null], []];
        yield 'a line on checking' => [$this->typed([], [['1010', '50.00']]), ['l1-account' => null], ['One of your own money accounts. Choose what the bill is for.']];
        yield 'a line on payables' => [$this->typed([], [['2100', '50.00']]), ['l1-account' => null], ['A bill\'s line can\'t be on this account. Choose another.']];
        yield 'a long line memo' => [$this->typed([], [['5010', '50.00', str_repeat('m', 501)]]), ['l1-memo' => null], []];
        yield 'everything at once' => [$this->typed(['vendor' => '', 'vendor_shown' => '', 'date' => '2027-04-20', 'due' => '2027-04-01'], [['1010', '49.00']]), ['b-vendor' => 'Choose the vendor the bill is from.', 'b-date' => null, 'b-due' => null, 'l1-account' => null, 'b-amount' => null], []];
    }

    public function test_every_refusal_is_at_its_field_with_the_form_as_typed_and_nothing_written(): void
    {
        $this->startBillBooks();
        $before = $this->rowsWritten();

        foreach ($this->refusals() as $what => [$form, $links, $says]) {
            $response = $this->ask($form);
            $html = (string) $response->assertStatus(422)->getContent();
            $said = $this->saidAt($html);
            $keys = array_keys($links);
            $found = array_keys($said);
            sort($keys);
            sort($found);
            $this->assertSame($keys, $found, $what);
            // A vendor that is not there can't be chosen again; the rest is kept.
            $this->assertRefused($response, array_replace($said, array_filter($links)), $says, $form['vendor'] === '9999' ? array_diff_key($form, ['vendor' => true]) : $form, $what);
            $this->assertSame($before, $this->rowsWritten(), $what);

            // The same answer to a question that was asked before it went wrong.
            $this->post(route('expenses.bills.store'), ['step' => 'confirm'] + $form)->assertStatus(422);
            $this->assertSame($before, $this->rowsWritten(), "{$what}, answered");
        }

        // Its last line can't be passed.
        $full = $this->typed([], array_fill(0, ExpenseForms::LINES_LIMIT, ['5010', '1.00']));
        $html = (string) $this->post(route('expenses.bills.store'), ['action' => 'add'] + $full)->assertStatus(422)->getContent();
        $this->assertPageSays($html, Reasons::sentence(Reasons::TOO_MANY_LINES));
        $this->assertCount(ExpenseForms::LINES_LIMIT, $this->formFields($html)['lines']);

        // In closed books.
        $this->travelTo('2027-06-10 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $before = $this->rowsWritten();
        $closed = $this->typed();
        $this->assertRefused($this->ask($closed), ['b-date' => 'The books are closed through May 31, 2027, so a bill can\'t be dated May 10, 2027. Date it on a day after May 31, 2027, or reopen May first.'], ['The books are closed through May 31, 2027. Date the bill after it.', 'The bill wasn\'t recorded.'], $closed, 'closed books');
        $this->assertSame($before, $this->rowsWritten());
        app(Lock::class)->reopen('2027-04-30', 'For the test');

        // A retired vendor's, and a retired account's.
        $gone = app(Contacts::class)->create(['name' => 'Gone Away Strings', 'is_vendor' => true]);
        app(Contacts::class)->retire($gone);
        $this->assertArrayHasKey('b-vendor', $this->saidAt((string) $this->ask($this->typed(['vendor' => (string) $gone->id, 'vendor_shown' => (string) $gone->id]))->assertStatus(422)->getContent()));
        app(ChartOfAccounts::class)->retire(LedgerAccount::query()->where('code', '6040')->sole());
        $this->assertArrayHasKey('l1-account', $this->saidAt((string) $this->ask($this->typed([], [['6040', '50.00']]))->assertStatus(422)->getContent()));
        $this->assertSame(0, VendorBill::query()->count());
    }

    /** @return array<string, string> field => what the summary says of it */
    private function saidAt(string $html): array
    {
        $said = [];

        foreach ((new \DOMXPath($this->loadHtml($html)))->query('//div[contains(@class, "error-summary")]//li/a') as $link) {
            /** @var \DOMElement $link */
            $said[substr($link->getAttribute('href'), 1)] = trim($link->textContent);
        }

        return $said;
    }

    public function test_before_bills_start_the_form_leads_to_the_setting(): void
    {
        $this->startExpenseBooks();
        $before = $this->rowsWritten();
        $html = (string) $this->ask($this->typed())->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'no start date');
        $this->assertPageSays($html, 'Bills have no start date yet, so nothing can be recorded or carried in. It is set in Settings, Bills.');
        $this->assertMatchesRegularExpression('~error-summary.*?<a href="'.preg_quote(route('bills-settings.edit'), '~').'">Bills have no start date yet</a>~s', $html);
        $this->assertSame($before, $this->rowsWritten());

        // And a bill from before it is refused on its date.
        $this->post(route('bills-settings.update'), ['start_date' => '2027-05-08'])->assertRedirect();
        $said = $this->saidAt((string) $this->ask($this->typed(['date' => '2027-05-07']))->assertStatus(422)->getContent());
        $this->assertSame(['b-date'], array_keys($said));
    }

    public function test_a_number_the_vendor_used_is_asked_about_only_after_it_was_refused_and_for_that_bill_alone(): void
    {
        $this->startBillBooks();
        $this->recordBill($this->billForm(['number' => 'K-100', 'bill_date' => '2027-05-04']), 'the first');
        $before = $this->rowsWritten();
        $form = $this->typed();

        // Nothing is said of it before the form is sent to be recorded.
        $this->assertStringNotContainsString('b-another', (string) $this->post(route('expenses.bills.store'), ['action' => 'totals'] + $form)->assertOk()->getContent());

        $html = $this->assertRefused($this->ask($form), ['b-number' => 'Bill 1 from Keyline Parts Supply already has the number K-100. Check the number, or tick that this is another bill.'],
            ['Bill 1, of May 4, 2027, already has this number.', 'This is another bill with the number K-100', 'Bill 1 from Keyline Parts Supply is for $50.00, dated May 4, 2027. Tick only if the vendor used its number twice.'], $form, 'the same number');
        $this->assertStringContainsString('href="'.route('expenses.bills.show', 1).'">Bill 1</a> from', $html);
        $this->assertSame($before, $this->rowsWritten());

        // A tick for another bill than the one that has the number is no answer.
        $this->ask(['another' => '99'] + $form)->assertStatus(422);

        // Ticked: it stays ticked on the form, through the question, and is recorded.
        $ticked = ['another' => '1'] + $form;
        $this->assertSame('1', $this->formFields((string) $this->post(route('expenses.bills.store'), ['action' => 'totals'] + $ticked)->assertOk()->getContent())['another']);
        $this->recordIt($ticked)->assertRedirect(route('expenses.bills.show', 2));
        $this->assertSame(['K-100', 'K-100'], VendorBill::query()->orderBy('id')->pluck('number')->all());

        // Another number: the tick is gone from the form.
        $this->assertStringNotContainsString('b-another', (string) $this->post(route('expenses.bills.store'), ['action' => 'totals', 'number' => 'K-101'] + $ticked)->assertOk()->getContent());
        // Another vendor's bill may have the number.
        $other = app(Contacts::class)->create(['name' => 'Tin Roof Signs', 'is_vendor' => true]);
        $this->ask($this->typed(['vendor' => (string) $other->id, 'vendor_shown' => (string) $other->id]))->assertOk();
    }

    public function test_receipts_that_can_not_be_kept_are_said_on_the_question_with_nothing_written(): void
    {
        $this->startBillBooks();
        $before = $this->rowsWritten();
        $html = (string) $this->recordIt($this->typed(), [self::upload(['name' => 'notes.txt', 'bytes' => 'plain words'])])->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'the question again');
        $this->assertPageSays($html, 'Record this bill?', 'The bill wasn\'t recorded.', 'notes.txt');
        $this->assertStringNotContainsString('The expense wasn\'t recorded.', $html);
        $this->assertSame($before, $this->rowsWritten());
        // The question still answers, with the same bill.
        $this->post(route('expenses.bills.store'), $this->formFields($html) + ['step' => 'confirm'])->assertRedirect(route('expenses.bills.show', 1));
    }

    public function test_a_bills_receipts_are_added_opened_and_taken_off_as_an_expenses_are(): void
    {
        $this->startBillBooks();
        $bill = $this->recordBill($this->billForm(), 'a bill');
        $page = route('expenses.bills.show', $bill);
        $this->post(route('expenses.bills.receipts.store', $bill), ['key' => md5('a receipt'), 'file' => self::upload(['name' => 'May.pdf', 'bytes' => $this->receiptPdf()])])->assertRedirect($page);
        $receipt = Receipts::of($bill)->sole();
        $this->assertSame(['vendor_bill', $bill->id, 'May.pdf'], [$receipt->document_type, $receipt->document_id, $receipt->name]);
        $html = (string) $this->get($page)->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'with a receipt');
        $this->assertStringContainsString('href="'.route('expenses.bills.receipt', [$bill, $receipt]).'"', $html);
        $this->get(route('expenses.bills.receipt', [$bill, $receipt]))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // One that is no receipt is said on the bill's page.
        $wrong = (string) $this->post(route('expenses.bills.receipts.store', $bill), ['key' => md5('no receipt'), 'file' => self::upload(['name' => 'notes.txt', 'bytes' => 'plain words'])])->assertStatus(422)->getContent();
        $this->assertPageSays($wrong, 'Bill 1', 'The receipt wasn\'t added.');
        $this->assertCount(1, Receipts::of($bill));

        // Taken off, with one question.
        $question = (string) $this->get(route('expenses.bills.receipt.remove', [$bill, $receipt]))->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'taking it off');
        $this->assertStringContainsString('action="'.route('expenses.bills.receipt.remove.store', [$bill, $receipt]).'"', $question);
        $this->post(route('expenses.bills.receipt.remove.store', [$bill, $receipt]), ['step' => 'confirm', 'reason' => 'The wrong paper', 'key' => md5('off')])->assertRedirect($page);
        $this->assertPageSays((string) $this->get($page)->getContent(), 'The wrong paper');
        // A bill's receipt is not an expense's, nor another bill's.
        $this->get(route('expenses.receipt', [$bill, $receipt]))->assertNotFound();
        $other = $this->recordBill($this->billForm(), 'another');
        $this->get(route('expenses.bills.receipt', [$other, $receipt]))->assertNotFound();
    }

    public function test_a_void_asks_once_and_void_and_copy_opens_the_form_filled_from_the_bill(): void
    {
        $this->startBillBooks();
        $bill = $this->recordBill($this->billForm(['number' => 'K-7', 'due_date' => '2027-06-01', 'memo' => 'Parts']), 'a bill');
        app(Receipts::class)->attach($bill, 'K-7.pdf', $this->receiptPdf(), md5('its receipt'));
        $before = $this->rowsWritten();
        $url = route('expenses.bills.void', $bill);
        $form = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($form, 'the void form');
        $this->assertPageSays($form, 'Void Bill 1', 'then the bill form filled from Bill 1', 'The copy is a new bill with a new number.', 'The vendor\'s number K-7', 'Due date June 1, 2027');

        // Refusals, each at its field.
        foreach ([
            'no reason' => [['date' => '2027-05-10', 'reason' => ''], ['v-reason']],
            'no date' => [['date' => 'soon', 'reason' => ''], ['v-date', 'v-reason']],
            'before the bill' => [['date' => '2027-05-09', 'reason' => 'Wrong'], ['v-date']],
            'a long reason' => [['date' => '2027-05-10', 'reason' => str_repeat('r', 501)], ['v-reason']],
        ] as $what => [$sent, $at]) {
            $refused = (string) $this->post($url, $sent + ['key' => md5('void')])->assertStatus(422)->getContent();
            $this->assertStrictMarkup($refused, $what);
            $this->assertSame($at, array_keys($this->saidAt($refused)), $what);
            $this->assertSame($before, $this->rowsWritten(), $what);
        }

        // The question.
        $question = (string) $this->post($url, ['date' => '2027-05-10', 'reason' => 'Wrong account', 'key' => md5('void')])->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($question, 'Void Bill 1?', '2100 Accounts payable falls by $50.00 and 5010 Parts used falls by the same in May.', 'A void is final: it can\'t be undone.', 'Bill 1 stays listed, marked void.', 'Reason Wrong account');
        $this->assertSame($before, $this->rowsWritten());
        $back = $this->formFields((string) $this->post($url, $this->formFields($question) + ['step' => 'edit'])->assertOk()->getContent());
        $this->assertSame(['2027-05-10', 'Wrong account'], [$back['date'], $back['reason']]);

        // "Void and copy": the bill is void, and the form is filled from it, its receipt kept.
        $question = (string) $this->post($url, ['date' => '2027-05-10', 'reason' => 'Wrong account', 'key' => md5('void'), 'copy' => '1'])->assertOk()->getContent();
        $this->assertPageSays($question, 'Then the bill form opens, filled from Bill 1 and dated May 10, 2027, ready to correct.');
        $answer = $this->formFields($question) + ['step' => 'confirm'];
        $this->post($url, $answer)->assertRedirect(route('expenses.bills.create', ['copy' => $bill->id]));
        $this->post($url, $answer)->assertRedirect();
        $this->assertSame(1, DocumentVoid::query()->count(), 'sent twice, voided once');
        $copy = (string) $this->get(route('expenses.bills.create', ['copy' => $bill->id]))->assertOk()->getContent();
        $this->assertStrictMarkup($copy, 'the copy');
        $this->assertPageSays($copy, 'Copied from Bill 1,', 'the copy is a new bill with a new number.', 'Receipts of Bill 1 to keep with the copy too', 'K-7.pdf');
        $filled = $this->formFields($copy);
        $this->assertSame([(string) $bill->contact_id, 'K-7', '50.00', '2027-05-10', '2027-06-01', 'Parts', (string) $this->accountId('5010')], [$filled['vendor'], $filled['number'], $filled['amount'], $filled['date'], $filled['due'], $filled['memo'], $filled['lines'][1]['account']]);

        // Corrected and recorded: the two name each other. A void bill's number is free again.
        $filled['lines'][1]['account'] = (string) $this->accountId('6040');
        $question = (string) $this->ask($filled)->assertOk()->getContent();
        $this->assertPageSays($question, 'It keeps this receipt of Bill 1 too: K-7.pdf. The voided bill keeps its own.', 'It is kept as the copy of Bill 1, which is void.');
        $this->post(route('expenses.bills.store'), $this->formFields($question) + ['step' => 'confirm'])->assertRedirect(route('expenses.bills.show', 2));
        $this->assertSame(1, VendorBill::query()->findOrFail(2)->copied_from_vendor_bill_id);
        $this->assertPageSays((string) $this->get(route('expenses.bills.show', 2))->getContent(), 'A copy. Made by "Void and copy" from Bill 1, which is void.', 'It kept that bill\'s date, May 10, 2027.', 'K-7.pdf');
        $this->assertPageSays((string) $this->get(route('expenses.bills.show', 1))->getContent(), 'It was copied to Bill 2.', 'Copied to Bill 2');
        // While a bill stands it is not copied, and one void is not voided again.
        $this->get(route('expenses.bills.create', ['copy' => 2]))->assertRedirect(route('expenses.bills.show', 2));
        $this->get($url)->assertRedirect(route('expenses.bills.show', 1));
        $this->assertTheBooksCheck('after a void and copy');
    }

    public function test_a_bill_with_a_payment_on_it_is_not_voided(): void
    {
        $this->startBillBooks();
        $bill = $this->recordBill($this->billForm(), 'a bill');
        $this->payBills($this->billPaymentForm(['amount_minor' => 2000], [[$bill, 2000]]), 'a part');
        $before = $this->rowsWritten();
        $html = (string) $this->post(route('expenses.bills.void.store', $bill), ['date' => '2027-05-10', 'reason' => 'Wrong', 'key' => md5('v')])->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'a payment in the way');
        $this->assertPageSays($html, 'Bill payment 1 ($20.00) is applied to Bill 1.');
        $this->assertSame($before, $this->rowsWritten());
    }

    /** R82 and R91: what a paid bill's page says of a credit the bill had no room for, one that is void, and one taken off. */
    public function test_a_bills_page_shows_what_was_taken_off_and_the_credits_its_table_does_not_show_whole(): void
    {
        $this->startBillBooks();
        $bill = $this->recordBill($this->billForm(), 'a bill');
        $payment = $this->payBills($this->billPaymentForm(['amount_minor' => 5000], [[$bill, 5000]]), 'all of it');
        $credit = $this->recordCredit($this->creditForm(['vendor_bill_id' => $bill->id]), 'after it was paid');
        $html = (string) $this->get(route('expenses.bills.show', $bill))->assertOk()->getContent();
        $this->assertPageSays($html, 'Paid', "{$credit->label()}, of May 10, 2027, for \$20.00, was recorded for Bill 1.");
        $this->voidIt($credit);
        $this->voidIt($payment, '2027-05-10', 'The wrong bill');
        $html = (string) $this->get(route('expenses.bills.show', $bill))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'taken off again');
        $this->assertPageSays($html, 'and voided on May 10, 2027.', 'taken off', 'A minus was taken off Bill 1: it is owed again from that date.', '−50.00', 'Owed on May 10, 2027 50.00', 'Open');
    }

    public function test_every_reason_a_bill_page_is_refused_for_has_its_words_and_place(): void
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
        $shared = $named('Bills/BillForms');
        // Said of a carried-in bill alone; and an expense's, which a bill's line says in its own words.
        $form = array_diff([...$named('Bills/Bills', 'Bills/BillAccounts'), ...$shared, ...$named('Expenses/ExpenseForms')], [Reasons::CARRIED_IN_NOT_BEFORE_START, Reasons::DATE_REQUIRED, Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE, Reasons::ACCOUNT_NOT_MONEY, Reasons::METHOD_INVALID, Reasons::PAYABLES_NEEDS_VENDOR]);
        $this->assertGreaterThan(20, count($form));
        $this->assertSame([], array_values(array_diff($form, array_keys(BillWords::FORM))), 'a reason a bill is refused for has no place on the form');
        $carriedIn = array_diff([...$named('Bills/CarriedIn'), ...$shared], [Reasons::BEFORE_PAYABLES_START, Reasons::VENDOR_RETIRED]);
        $this->assertSame([], array_values(array_diff($carriedIn, array_keys(BillWords::CARRIED_IN))), 'a reason a carried-in bill is refused for has no place on its form');
        // The other two are a vendor credit's.
        $void = array_diff($named('Bills/BillVoids'), [Reasons::CREDIT_WAS_REFUNDED, Reasons::VOID_BEFORE_REFUND_VOID]);
        $this->assertGreaterThan(6, count($void));
        $this->assertSame([], array_values(array_diff([...$void, Reasons::DATE_INVALID], array_keys(BillWords::VOID))), 'a reason a bill\'s void is refused for has no place on its form');
    }
}
