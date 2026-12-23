<?php

namespace Tests\Feature\Expenses;

use App\Contacts\Contacts;
use App\Expenses\ExpenseAccounts;
use App\Expenses\Vendors;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerAccount;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsExpenses;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * The expense forms (the expenses plan's sections C, G and I; mockups/books-0.8,
 * BM132 to BM145 and BM153 to BM158): each approved sheet's words, every
 * refusal at once on its field with what was typed kept and nothing written,
 * the question before anything is recorded, and a form sent twice recording
 * once. The sheets that need the fixture's own moments are in one replay; the
 * rest use the small books of May 10, 2027.
 */
class ExpenseFormsTest extends TestCase
{
    use ReadsBookPages;
    use RecordsExpenses, ReplaysLarkspurExpenses {
        ReplaysLarkspurExpenses::accountId insteadof RecordsExpenses;
    }
    use RunsOnEngines;
    use SendsExpenseForms;

    public function test_each_sheets_refusal_and_question_reads_as_approved(): void
    {
        $attempts = array_column(self::expensesFixture()['not_posted'], null, 'key');
        $events = array_column(self::expensesFixture()['events'], null, 'key');
        $closed = 'The books are closed through ';
        $refused = [
            'lines-short-by-a-cent' => [['l1-amount' => 'The lines add up to $449.99, $0.01 less than the payment of $450.00. Change a line, or the amount, so they agree.'], ['The lines are $0.01 short of the payment.', 'Lines add up to $449.99: $0.01 left to place.']],
            'line-on-retired-6110' => [['l1-account' => '6110 Trade show fees was retired on February 1, 2026 and takes no new lines. Choose another account.'], ['Retired on February 1, 2026. Choose another account.']],
            'line-on-sales-tax-payable' => [['l1-account' => '2200 Sales tax payable moves only by invoices and by a sales tax payment, so the sales tax summary stays whole. Pay the $2.56 with Record a payment under Sales, Sales tax.'], ['Sales tax collected is paid with Record a payment under Sales tax.', '2200 Sales tax payable is a liability: this line is not an expense.']],
            'line-on-receivables' => [['l1-account' => '1200 Accounts receivable holds what customers owe, which moves only through invoicing.'], []],
            'line-on-the-paying-bank' => [['l1-account' => '1010 Checking is one of your own money accounts. Use Transfer to move money between your own accounts.'], ['A bank or card account: use Transfer.', '1010 Checking is an asset: this line is not an expense.']],
            'paid-from-bank-fees' => [['x-money' => 'Choose a bank or card account that is in the chart and not retired: money is paid from and into those only.'], []],
            'payables-without-vendor' => [['x-vendor' => 'Line 1 is on 2100 Accounts payable, which is kept by vendor. Choose the vendor whose bill this pays.'], ['A line on 2100 Accounts payable needs the vendor it pays.', 'Payables are kept by vendor: choose the vendor above.']],
            'zero-line' => [['l2-amount' => 'Line 2 is $0.00. A line may be a minus, but never $0.00: remove line 2, or give it an amount.'], ['A line can\'t be $0.00. Remove it, or give it an amount.']],
            'expense-into-closed' => [['x-date' => $closed.'May 31, 2027, so an expense can\'t be dated May 30, 2027. Date it on a day after May 31, 2027, or reopen May first.'], [$closed.'May 31, 2027. Date the expense after it.', $closed.'May 31, 2027. Expenses dated after it can be recorded.']],
        ];
        $seen = 0;

        $this->replayLarkspurExpenses(function (string $key) use ($attempts, $events, $refused, &$seen): void {
            foreach ($attempts as $name => $attempt) {
                if ($attempt['after'] === $key && isset($refused[$name])) {
                    $this->travelTo("{$attempt['attempted_on']} 12:00:00");
                    $before = $this->rowsWritten();
                    $form = $this->typedExpense($attempt['expense'], $name);
                    $html = $this->assertRefused($this->askToRecord($form), $refused[$name][0], ['The expense wasn\'t recorded.', ...$refused[$name][1]], $form, $name);
                    $this->assertSame(str_starts_with($name, 'line-on-') || $name === 'paid-from-bank-fees', str_contains($html, 'As sent, not offered'), "{$name}: an account the form does not offer is kept as sent");
                    // Sent past the question, it is refused the same way by the service.
                    $this->assertRefused($this->post(route('expenses.store'), $form + ['step' => 'confirm']), $refused[$name][0], $refused[$name][1], $form, "{$name}, confirmed");
                    $this->assertSame($before, $this->rowsWritten(), "{$name} writes nothing");
                    $seen++;
                }
            }

            match ($key) {
                'exp-keyline-bill' => $this->theOneLineForm($events['exp-corliss-may']),
                'exp-corliss-may' => $this->theSplitAndItsQuestion($events['exp-keyline-tool']),
                'exp-corliss-fuel-may' => $this->theDrawsQuestion($events['exp-draw-may']),
                'ref-keyline-parts' => $this->theVoidARefundStandsInTheWayOf(),
                'exp-corliss-jun-wrong' => $this->theVoidForm(),
                'exp-cedar-jul' => $this->theVoidOfAnExpenseInClosedBooks(),
                'void-corliss-fuel-may' => $this->theCopyOfAnExpenseInClosedBooks(),
                'exp-fernhill-payroll' => $this->theNegativeLine($events['exp-keyline-jul']),
                default => null,
            };
        });

        $this->assertSame(count($refused), $seen, 'every refusal was tried');
    }

    /** BM132, expense-form: one line, its account filled from the vendor's default. */
    private function theOneLineForm(array $event): void
    {
        $this->travelTo('2027-05-07 12:00:00');
        $form = $this->typedExpense($event, 'one line, looked at');
        $form['vendor_shown'] = '';
        $form['lines'][1]['account'] = '';
        $html = (string) $this->post(route('expenses.store'), $form + ['action' => 'totals'])->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'one line');
        $this->assertSame((string) $this->accountId('6030'), $this->formFields($html)['lines'][1]['account']);
        $this->assertPageSays($html, 'A payment out of a bank or card account.', 'Payment 62.40', 'Lines 62.40', 'Lines add up to $62.40: nothing left to place.', 'A label only: nothing is charged or processed.', 'Worked out by Anvil Books when you choose Update totals or Record the expense, never by the browser.', 'Next, one question says what will be recorded, before anything is.');
    }

    /** BM133, expense-split-left, BM134, expense-split, and BM144, expense-confirm-split. */
    private function theSplitAndItsQuestion(array $event): void
    {
        $this->travelTo('2027-05-10 12:00:00');
        $before = $this->rowsWritten();
        $form = $this->typedExpense($event, 'a split, looked at');
        $left = $form;
        $left['lines'][1]['amount'] = '349.00';
        $left['lines'][2]['amount'] = '';
        $html = (string) $this->post(route('expenses.store'), $left + ['action' => 'totals'])->assertOk()->getContent();
        $this->assertPageSays($html, 'Payment 418.60', 'Lines 349.00', 'Left to place 69.60', 'Lines add up to $349.00: $69.60 left to place.', '1500 Tools and equipment is an asset: this line is not an expense.');
        $html = (string) $this->post(route('expenses.store'), $form + ['action' => 'totals'])->assertOk()->getContent();
        $this->assertPageSays($html, 'Lines add up to $418.60: nothing left to place.', 'Left to place 0.00');
        $this->assertStringContainsString('balance-bar ok', $html);

        $question = (string) $this->askToRecord($form)->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($question, 'Record this expense?', 'Date May 10, 2027', 'Paid from 2010 Credit card', 'Vendor Keyline Parts Supply', 'Method Card', 'Amount $418.60',
            'It posts to the books on May 10, 2027: 2010 Credit card owed up by $418.60, and each line\'s account by its amount, Keyline Parts Supply named on every line.',
            'Line 1, 1500 Tools and equipment, is an asset. It does not lower profit, and it is not on the income statement. Line 2 is an expense.',
            'It takes the next expense number when it is recorded.', 'It is recorded once and never edited: a mistake is corrected by voiding it, or by "Void and copy".', 'Back to the form, as typed',
            'The money line comes first. One ledger line for each line of the form, in its order, never netted by account, so each line\'s memo stays.');
        $this->assertSame([
            ['2010 Credit card', 'Keyline Parts Supply', '', '418.60'],
            ['1500 Tools and equipment1500 Tools and equipment is an asset: this line is not an expense.', 'Keyline Parts Supply', '349.00', ''],
            ['5010 Parts used', 'Keyline Parts Supply', '69.60', ''],
        ], $this->tableRows($question, 'The lines it posts'));

        // Back to the form, as typed.
        $back = (string) $this->post(route('expenses.store'), $this->formFields($question) + ['step' => 'edit'])->assertOk()->getContent();
        $this->assertEquals($form, $this->formFields($back));
        $this->assertSame($before, $this->rowsWritten(), 'looking writes nothing');
    }

    /** BM145, expense-confirm-draw. */
    private function theDrawsQuestion(array $event): void
    {
        $this->travelTo('2027-05-28 12:00:00');
        $question = (string) $this->askToRecord($this->typedExpense($event, 'a draw, looked at'))->assertOk()->getContent();
        $this->assertPageSays($question, 'Vendor No vendor', 'Method Bank transfer', 'It posts to the books on May 28, 2027: 1010 Checking down by $2,000.00, 3020 Owner\'s draws up by the same.',
            '3020 Owner\'s draws is equity: this line is not an expense. It is money you took out of the business, so it lowers equity, not profit, and it is not on the income statement.',
            'It names no vendor, so no line names a contact.', 'Money the owner puts in is not recorded here: it stays a journal entry.');
    }

    /** BM156, expense-void-refused-refund: a sentence of its own, on no field. */
    private function theVoidARefundStandsInTheWayOf(): void
    {
        $before = $this->rowsWritten();
        $form = ['key' => md5('void 4'), 'date' => '2027-05-24', 'reason' => 'Tried to undo the whole charge.'];
        $this->assertRefused($this->post(route('expenses.void.store', 4), $form), [], ['Expense 4 wasn\'t voided.', 'Refund 7 (May 24, 2027, $69.60) refunds Expense 4. Void the refund first, then void the expense.'], $form, 'a void a refund stands in the way of');
        $this->assertStringContainsString('<p><a href="'.route('expenses.show', 7).'">Refund 7</a> (May 24, 2027', (string) $this->post(route('expenses.void.store', 4), $form)->getContent());
        $this->assertSame($before, $this->rowsWritten());
    }

    /** BM153, expense-void-form. */
    private function theVoidForm(): void
    {
        $this->travelTo('2027-06-04 12:00:00');
        $html = (string) $this->get(route('expenses.void', ['expense' => 13, 'copy' => 1]))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'the void form');
        $this->assertPageSays($html, 'A void cancels a recorded expense by an entry that turns its lines around. Expense 13 keeps its number and stays listed, marked void.', 'The books are closed through April 30, 2027. A void is dated after it.', 'Method Debit card', 'Amount $75.10', 'Posted as J-0156',
            'On or after the expense\'s date, and after the books\' closed date.', '"Void and copy" does both in one step: the void, then the expense form filled from Expense 13, ready to correct. The copy is a new expense with a new number.', 'Next, one question says what will be recorded, before anything is.');
        $this->assertSame('2027-06-04', $this->formFields($html)['date']);
        $this->assertStringNotContainsString('in closed books', $html);
    }

    /** BM154, expense-void-closed, BM155, expense-void-refused-closed, and BM157, expense-void-confirm. */
    private function theVoidOfAnExpenseInClosedBooks(): void
    {
        $this->travelTo('2027-07-02 12:00:00');
        $before = $this->rowsWritten();
        $this->assertPageSays((string) $this->get(route('expenses.void', 8))->assertOk()->getContent(), 'Expense 8 is dated May 26, 2027, in closed books. Its void is dated in open books, so the closed months keep their figures and the void counts in the month it is dated.');

        $form = ['key' => md5('void 8'), 'date' => '2027-05-31', 'reason' => 'Personal fuel, not the business\'s.'];
        $this->assertRefused($this->post(route('expenses.void.store', 8), $form + ['copy' => '1']), ['v-date' => 'The books are closed through May 31, 2027, so a void can\'t be dated May 31, 2027. Date it on a day after May 31, 2027: May keeps the $48.00, and the void lowers the month it is dated.'], ['Expense 8 wasn\'t voided.', 'The books are closed through May 31, 2027. Date the void after it.'], $form, 'a void into closed books');

        $form['date'] = '2027-07-02';
        $question = (string) $this->post(route('expenses.void.store', 8), $form + ['copy' => '1'])->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'the void\'s question');
        $this->assertPageSays($question, 'Void Expense 8?', 'Expense 8 May 26, 2027, Corliss Fuel and Auto, $48.00', 'Void date July 2, 2027', 'Reason Personal fuel, not the business\'s.',
            'It posts a reversal dated July 2, 2027: every line of J-0150 turned around, so 2010 Credit card owed falls by $48.00 and 6030 Van fuel and upkeep falls by the same in July.',
            'May is closed: May keeps the $48.00, and its figures do not change.', 'Then the expense form opens, filled from Expense 8 and dated July 2, 2027, ready to correct.', 'Expense 8 stays listed, marked void. Nothing recorded is edited.', 'The reversal of J-0150', 'Each line of J-0150 with its debit and credit swapped, dated July 2, 2027.');
        $this->assertSame([['2010 Credit card', 'Corliss Fuel and Auto', '48.00', ''], ['6030 Van fuel and upkeep', 'Corliss Fuel and Auto', '', '48.00']], $this->tableRows($question, 'The lines it posts'));
        $this->assertSame($before, $this->rowsWritten());
    }

    /** BM158, expense-copy-form. */
    private function theCopyOfAnExpenseInClosedBooks(): void
    {
        $html = (string) $this->get(route('expenses.create', ['copy' => 8]))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'the copy');
        $this->assertPageSays($html, 'Copied from Expense 8, which was voided on July 2, 2027 by J-0166. Its date, May 26, 2027, is in closed books, so the copy is dated July 2, 2027. Change what was wrong, then record it: the copy is a new expense with a new number.');
        $form = $this->formFields($html);
        $this->assertSame(['8', '2027-07-02', '48.00', 'card'], [$form['copied_from'], $form['date'], $form['amount'], $form['method']]);
        $this->assertSame([1 => ['account' => (string) $this->accountId('6030'), 'amount' => '48.00', 'memo' => '']], $form['lines']);
    }

    /** BM136, expense-negative-line. */
    private function theNegativeLine(array $event): void
    {
        $this->travelTo('2027-07-12 12:00:00');
        $form = $this->typedExpense($event, 'a minus, looked at');
        $this->assertPageSays((string) $this->post(route('expenses.store'), $form + ['action' => 'totals'])->assertOk()->getContent(), 'Lines add up to $125.00: nothing left to place.');
        $this->assertSame([['2010 Credit card', 'Keyline Parts Supply', '', '125.00'], ['5010 Parts used', 'Keyline Parts Supply', '140.00', ''], ['5010 Parts used', 'Keyline Parts Supply', '', '15.00']], $this->tableRows((string) $this->askToRecord($form)->assertOk()->getContent(), 'The lines it posts'));
    }

    /** @param array<string, mixed> $changes @return array<string, mixed> $62.40 of fuel on the card */
    private function fuel(array $changes = []): array
    {
        return $changes + $this->typedExpense(['date' => '2027-05-07', 'vendor' => 'Keyline Parts Supply', 'paid_from' => '2010', 'method' => 'card', 'reference' => 'A1', 'memo' => 'Fuel', 'amount' => 6240, 'lines' => [['account' => '6030', 'amount' => 6240, 'memo' => 'The van']]], 'fuel');
    }

    public function test_a_form_recorded_through_its_question_records_what_the_service_records_and_once(): void
    {
        $this->startExpenseBooks();
        $sent = $this->recordThroughThePages($this->fuel())->assertRedirect(route('expenses.show', 1));
        $expense = Expense::query()->sole();
        $this->assertSame([md5('fuel'), '2027-05-07', $this->vendor()->id, $this->accountId('2010'), 6240, 'card', 'A1', 'Fuel'], [$expense->request_key, substr((string) $expense->expense_date, 0, 10), $expense->contact_id, $expense->account_id, $expense->amount_minor, $expense->method, $expense->reference, $expense->memo]);
        $this->assertSame([['2010', -6240, $this->vendor()->id, null], ['6030', 6240, $this->vendor()->id, 'The van']], $this->postedLines($expense->entry_id));
        $entry = $this->entryOf($expense)->number;
        $this->assertPageSays((string) $this->get((string) $sent->headers->get('Location'))->getContent(), "Expense 1 was recorded, as {$entry}.");

        // BM149, expense-repeat: the same form sent again records nothing, whatever it says now.
        $before = $this->rowsWritten();
        $again = $this->recordThroughThePages($this->fuel(['memo' => 'Sent twice']))->assertRedirect(route('expenses.show', 1));
        $this->assertPageSays((string) $this->get((string) $again->headers->get('Location'))->getContent(), "This form was sent already. Expense 1 was recorded once, as {$entry}; nothing new was recorded.");
        $this->assertSame($before, $this->rowsWritten());
    }

    public function test_everything_wrong_is_said_at_once_each_on_its_field_and_an_empty_row_shifts_nothing(): void
    {
        $this->startExpenseBooks();
        $before = $this->rowsWritten();
        $form = $this->fuel([
            'date' => '2027-02-30', 'account' => '', 'amount' => '1.2.3', 'method' => 'barter', 'reference' => str_repeat('r', 101), 'memo' => str_repeat('m', 501),
            'lines' => [1 => ['account' => '', 'amount' => '', 'memo' => ''], 2 => ['account' => '', 'amount' => '', 'memo' => str_repeat('l', 256)], 3 => ['account' => (string) $this->accountId('6030'), 'amount' => 'ten', 'memo' => '']],
        ]);
        $response = $this->askToRecord($form)->assertStatus(422);
        $xpath = new \DOMXPath($this->loadHtml((string) $response->getContent()));
        $fields = array_map(static fn (\DOMNode $link): string => substr((string) $link->attributes?->getNamedItem('href')?->nodeValue, 1), iterator_to_array($xpath->query('//div[contains(@class, "error-summary")]//li/a')));
        sort($fields);
        $this->assertSame(['l2-account', 'l2-amount', 'l2-memo', 'l3-amount', 'x-amount', 'x-date', 'x-memo', 'x-method', 'x-money', 'x-ref'], $fields, 'one problem for each field');
        $this->assertPageSays((string) $response->getContent(), 'Enter the date as a whole date, such as 2027-05-07.', 'Choose the bank or card account it was paid from.', 'Line 2 has no account. Choose one.', 'Line 2 has no amount. Give it one, or remove the line.', 'Line 2\'s memo is at most 255 characters.', 'A line\'s amount can\'t be read.');
        $this->assertSame(['bad', 'bad'], array_map(static fn (\DOMNode $row): string => (string) $row->attributes?->getNamedItem('class')?->nodeValue, array_values(array_filter(iterator_to_array($xpath->query('//table[contains(@class, "exp-lines")]/tbody/tr')), static fn (\DOMNode $row): bool => $row->attributes?->getNamedItem('class') !== null))));
        $this->assertSame('ten', $this->formFields((string) $response->getContent())['lines'][3]['amount']);

        // Nothing at all.
        $html = (string) $this->askToRecord([])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Enter the amount of the payment.', 'The payment has no line. Choose an account and give an amount on line 1.', 'No amounts yet.');
        $this->assertSame($before, $this->rowsWritten());
    }

    public function test_a_retired_vendor_a_wrong_one_and_too_many_lines_are_refused(): void
    {
        $this->startExpenseBooks();
        $retired = app(Contacts::class)->create(['name' => 'Oldfield Supply', 'is_vendor' => true]);
        app(Contacts::class)->retire($retired);
        $form = $this->fuel(['vendor' => (string) $retired->id, 'vendor_shown' => (string) $retired->id]);
        $this->assertRefused($this->askToRecord($form), ['x-vendor' => 'Oldfield Supply is retired, so it takes no new expense. Restore it first, or choose another vendor.'], ['Oldfield Supply (retired)'], $form, 'a retired vendor');
        $this->assertPageSays((string) $this->askToRecord($this->fuel(['vendor' => '99999']))->assertStatus(422)->getContent(), 'The vendor chosen is not among the contacts.');
        $line = ['account' => (string) $this->accountId('6030'), 'amount' => '1.00', 'memo' => ''];
        $many = $this->fuel(['amount' => '101.00', 'lines' => array_fill(1, 101, $line)]);
        $html = (string) $this->askToRecord($many)->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'A payment has at most 100 lines.');
        $this->assertCount(101, $this->formFields($html)['lines'], 'every line sent is kept');
        $full = $this->fuel(['amount' => '100.00', 'lines' => array_fill(1, 100, $line)]);
        $this->assertCount(100, $this->formFields((string) $this->post(route('expenses.store'), $full + ['action' => 'add'])->assertStatus(422)->getContent())['lines']);
        $this->askToRecord($full)->assertOk();
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_lines_are_added_and_removed_without_a_script_and_enter_only_works_the_totals_out(): void
    {
        $this->startExpenseBooks();
        $html = (string) $this->get(route('expenses.create'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'the empty form');
        $this->assertStringNotContainsString('data-balance-bar', $html);
        $empty = $this->formFields($html);
        $this->assertSame(['2027-05-10', '', '', [1 => ['account' => '', 'amount' => '', 'memo' => '']]], [$empty['date'], $empty['account'], $empty['vendor'], $empty['lines']]);
        // Enter presses the form's first button, which records nothing.
        $xpath = new \DOMXPath($this->loadHtml($html));
        $first = $xpath->query('//main//form[@method="post"]//button')->item(0);
        $this->assertSame(['action', 'totals'], [$first?->attributes?->getNamedItem('name')?->nodeValue, $first?->attributes?->getNamedItem('value')?->nodeValue]);

        $added = $this->formFields((string) $this->post(route('expenses.store'), $this->fuel() + ['action' => 'add'])->assertOk()->getContent());
        $this->assertSame(['account' => '', 'amount' => '', 'memo' => ''], $added['lines'][2]);
        $this->assertSame(md5('fuel'), $added['key'], 'the key stays with the form');
        $added['lines'][2] = ['account' => (string) $this->accountId('6040'), 'amount' => '1.00', 'memo' => 'Two'];
        $removed = $this->formFields((string) $this->post(route('expenses.store'), $added + ['remove' => '1'])->assertOk()->getContent());
        $this->assertSame([1 => $added['lines'][2]], $removed['lines']);
        $last = $this->formFields((string) $this->post(route('expenses.store'), $removed + ['remove' => '1'])->assertOk()->getContent());
        $this->assertSame([1 => ['account' => '', 'amount' => '', 'memo' => '']], $last['lines'], 'a form keeps one line');
        $this->assertSame(0, Expense::query()->count());
    }

    /** With no script the page is drawn again, so its markup says where a person at the keyboard goes on. */
    public function test_after_a_line_is_added_or_removed_the_focus_starts_on_the_line_that_is_there_now(): void
    {
        $this->startExpenseBooks();
        $starts = fn (array $sent): array => array_map(
            static fn (\DOMNode $field): string => (string) $field->attributes?->getNamedItem('id')?->nodeValue,
            iterator_to_array((new \DOMXPath($this->loadHtml((string) $this->post(route('expenses.store'), $sent)->assertOk()->getContent())))->query('//*[@autofocus]')),
        );
        $lines = array_map(static fn (string $amount): array => ['account' => '', 'amount' => $amount, 'memo' => ''], [1 => '1.00', 2 => '2.00', 3 => '3.00']);
        $form = ['lines' => $lines] + $this->fuel();

        $this->assertSame(['l4-account'], $starts($form + ['action' => 'add']), 'the new line');
        $this->assertSame(['l2-account'], $starts($form + ['remove' => '2']), 'the line that took its place');
        $this->assertSame(['l2-account'], $starts($form + ['remove' => '3']), 'the last line went: the one before it');
        $this->assertSame(['l1-account'], $starts(['lines' => [1 => $lines[1]]] + $form + ['remove' => '1']), 'the only line is emptied');
        $this->assertSame([], $starts($form + ['action' => 'totals']), 'nothing was added or removed');
        $this->assertStringNotContainsString('autofocus', (string) $this->get(route('expenses.create'))->assertOk()->getContent());
    }

    public function test_choosing_a_vendor_fills_line_1_and_never_replaces_an_account_the_person_chose(): void
    {
        $this->startExpenseBooks();
        [$parts, $fuel, $fees] = [(string) $this->accountId('5010'), (string) $this->accountId('6030'), (string) $this->accountId('6040')];
        app(Vendors::class)->setDefaultAccount($this->vendor(), (int) $parts);
        $other = app(Contacts::class)->create(['name' => 'Corliss Fuel and Auto', 'is_vendor' => true]);
        app(Vendors::class)->setDefaultAccount($other, (int) $fuel);
        $send = fn (array $form): array => $this->formFields((string) $this->post(route('expenses.store'), $form + ['action' => 'totals'])->assertOk()->getContent());
        $keyline = (string) $this->vendor()->id;

        $empty = $this->formFields((string) $this->get(route('expenses.create'))->getContent());
        $filled = $send(['vendor' => $keyline] + $empty);
        $this->assertSame([$parts, $keyline, $parts], [$filled['lines'][1]['account'], $filled['vendor_shown'], $filled['filled']]);
        $this->assertSame($fuel, $send(['vendor' => (string) $other->id] + $filled)['lines'][1]['account'], 'an account filled for the vendor before moves with the vendor');
        $chosen = $filled;
        $chosen['lines'][1]['account'] = $fees;
        $this->assertSame($fees, $send(['vendor' => (string) $other->id] + $chosen)['lines'][1]['account'], 'one the person chose stays');
        $cleared = $filled;
        $cleared['lines'][1]['account'] = '';
        $this->assertSame('', $send($cleared)['lines'][1]['account'], 'one taken away again stays away');
        // The link from a vendor opens the form filled.
        $this->assertSame([$keyline, $parts], [$this->formFields($html = (string) $this->get(route('expenses.create', ['vendor' => $keyline]))->getContent())['vendor'], $this->formFields($html)['lines'][1]['account']]);
        // Chosen and recorded in one go: the question shows the account filled.
        $this->assertPageSays((string) $this->askToRecord(['vendor' => $keyline, 'date' => '2027-05-07', 'account' => (string) $this->accountId('2010'), 'amount' => '5.00', 'lines' => [1 => ['account' => '', 'amount' => '5.00', 'memo' => '']]] + $empty)->assertOk()->getContent(), '5010 Parts used up by the same');
    }

    public function test_a_void_and_a_void_and_copy_go_through_their_question_and_happen_once(): void
    {
        $this->startExpenseBooks();
        $this->recordThroughThePages($this->fuel());
        $this->recordThroughThePages($this->fuel(['key' => md5('second')]));
        $void = fn (int $id, array $form): TestResponse => $this->post(route('expenses.void.store', $id), $this->formFields((string) $this->post(route('expenses.void.store', $id), $form)->assertOk()->getContent()) + ['step' => 'confirm']);
        $form = ['key' => md5('void 1'), 'date' => '2027-05-10', 'reason' => 'Entered twice', 'copy' => '0'];
        $void(1, $form)->assertRedirect(route('expenses.show', 1));
        $made = DocumentVoid::query()->sole();
        $this->assertSame([md5('void 1'), 'Entered twice', 1], [$made->request_key, $made->reason, $made->document_id]);
        $this->assertSame([['2010', 6240, $this->vendor()->id, null], ['6030', -6240, $this->vendor()->id, 'The van']], $this->postedLines($made->reversal_entry_id));
        $this->assertPageSays((string) $this->get(route('expenses.show', 1))->getContent(), 'Expense 1 was voided, as ');

        // Sent again: the first void, nothing new. A different void of it: refused, in words.
        $before = $this->rowsWritten();
        $this->post(route('expenses.void.store', 1), $form + ['step' => 'confirm'])->assertRedirect(route('expenses.show', 1));
        $this->assertPageSays((string) $this->get(route('expenses.show', 1))->getContent(), 'This form was sent already. Expense 1 was voided once, as ');
        $this->assertPageSays((string) $this->post(route('expenses.void.store', 1), ['reason' => 'Another reason', 'key' => md5('other')] + $form)->assertStatus(422)->getContent(), 'It was voided already, on May 10, 2027 by ');
        $this->get(route('expenses.void', 1))->assertRedirect(route('expenses.show', 1));
        $this->assertSame($before, $this->rowsWritten());

        // Nothing given: both fields say so.
        $this->assertRefused($this->post(route('expenses.void.store', 2), ['date' => '', 'reason' => ' ']), ['v-date' => 'Enter the date as a whole date, such as 2027-06-04.', 'v-reason' => 'Give the reason for the void.'], [], [], 'an empty void');
        $this->assertRefused($this->post(route('expenses.void.store', 2), ['date' => '2027-05-01', 'reason' => str_repeat('x', 501)]), ['v-reason' => 'The reason is at most 500 characters.', 'v-date' => 'Expense 2 is dated May 7, 2027. Date the void on or after it.'], [], [], 'a void before its document');

        // Void and copy: the void, then the form filled from it, which records a copy that names it.
        $this->get(route('expenses.create', ['copy' => 2]))->assertRedirect(route('expenses.show', 2));
        $void(2, ['key' => md5('void 2'), 'copy' => '1', 'reason' => 'Wrong account'] + $form)->assertRedirect(route('expenses.create', ['copy' => 2]));
        $copy = $this->formFields((string) $this->get(route('expenses.create', ['copy' => 2]))->assertOk()->getContent());
        $this->assertEquals(['copied_from' => '2'] + array_diff_key($this->fuel(), ['key' => 0]), array_diff_key($copy, ['key' => 0]));
        $copy['lines'][1]['account'] = (string) $this->accountId('6040');
        $this->assertPageSays((string) $this->askToRecord($copy)->getContent(), 'It is kept as the copy of Expense 2, which is void.');
        $this->recordThroughThePages($copy)->assertRedirect(route('expenses.show', 3));
        $this->assertSame(2, Expense::query()->findOrFail(3)->copied_from_expense_id);
        $this->assertSame($this->accountId('6040'), Expense::query()->findOrFail(3)->lines()->sole()->account_id);
    }

    /** BM135, expense-picker: what the picker holds and its groups. */
    public function test_a_form_offers_only_what_may_be_named(): void
    {
        $this->startExpenseBooks();
        $xpath = new \DOMXPath($this->loadHtml((string) $this->get(route('expenses.create'))->getContent()));
        $groups = array_map(static fn (\DOMNode $group): string => (string) $group->attributes?->getNamedItem('label')?->nodeValue, iterator_to_array($xpath->query('//select[@id="l1-account"]/optgroup')));
        $this->assertSame('Expense', $groups[0], 'expenses first');
        $this->assertContains('Expense, cost of sales', $groups);
        $this->assertContains('Asset, fixed asset', $groups);
        $this->assertContains('Equity, owner\'s draws', $groups);
        $offered = array_map(static fn (\DOMNode $option): int => (int) $option->attributes?->getNamedItem('value')?->nodeValue, iterator_to_array($xpath->query('//select[@id="l1-account"]//option[@value != ""]')));
        $allowed = LedgerAccount::query()->get()->filter(static fn (LedgerAccount $account): bool => ExpenseAccounts::refusals($account) === [])->modelKeys();
        sort($offered);
        sort($allowed);
        $this->assertSame($allowed, $offered);
        $this->assertSame(['Bank', 'Credit card'], array_map(static fn (\DOMNode $group): string => (string) $group->attributes?->getNamedItem('label')?->nodeValue, iterator_to_array($xpath->query('//select[@id="x-money"]/optgroup'))));
    }
}
