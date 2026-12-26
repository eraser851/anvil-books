<?php

namespace Tests\Feature\Expenses;

use App\Models\Expense;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsExpenses;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Sales › Sales tax › Record a payment (the expenses plan's section F;
 * mockups/books-0.8, BM151, BM173 to BM175 and BM177): the figures of the dates
 * it covers, the tax paid over filled in, its refusals, its question, its page,
 * its void, and its place on the sales tax page.
 */
class TaxPaymentPagesTest extends TestCase
{
    use ReadsBookPages;
    use RecordsExpenses, ReplaysLarkspurExpenses {
        ReplaysLarkspurExpenses::accountId insteadof RecordsExpenses;
    }
    use RunsOnEngines;
    use SendsExpenseForms;

    public function test_the_sheets_read_as_approved_at_their_own_moment(): void
    {
        $attempt = array_column(self::expensesFixture()['not_posted'], null, 'key')['tax-all-on-payable']['sales_tax_payment'];
        $payment = array_column(self::expensesFixture()['events'], null, 'key')['tax-q2'];
        $seen = [];
        $this->replayLarkspurExpenses(function (string $key) use ($attempt, $payment, &$seen): void {
            if ($key === 'exp-keyline-jul') {
                $this->travelTo('2027-07-15 12:00:00');
                // From the page of the quarter, and with no dates asked for: the last whole quarter either way.
                $tax = (string) $this->get(route('sales.tax', ['from' => '2027-04-01', 'to' => '2027-06-30']))->assertOk()->getContent();
                $this->assertStringContainsString(e(route('sales.tax.payments.create', ['from' => '2027-04-01', 'to' => '2027-06-30'])), $tax);
                $this->assertStringContainsString('"'.route('sales.tax.payments.create').'"', (string) $this->get(route('sales.tax'))->getContent());

                foreach ([[], ['from' => '2027-04-01', 'to' => '2027-06-30'], ['from' => '2027-06-30', 'to' => '2027-04-01']] as $asked) {
                    $html = (string) $this->get(route('sales.tax.payments.create', $asked))->assertOk()->getContent();
                    $form = $this->formFields($html);
                    $this->assertSame(['2027-07-15', '2027-04-01', '2027-06-30', '5.04', ''], [$form['date'], $form['tax_from'], $form['tax_to'], $form['tax_paid_over'], $form['vendor']]);
                }

                // BM173, tax-payment-form.
                $this->assertStrictMarkup($html, 'the payment\'s form');
                $this->assertPageSays($html, 'Record a payment', 'It records money paid; it is not a return.', 'The books are closed through June 30, 2027. Payments dated after it can be recorded.', 'The period it covers, from', 'April 1, 2027 to June 30, 2027: net tax charged $5.04; 2200 Sales tax payable on July 15, 2027: $5.04. The summary for these dates',
                    'Lowers 2200 Sales tax payable. At most what it holds on the date paid.', 'Other lines: tax you did not collect, a penalty, interest', 'About sales tax: what Anvil Books does not do');
                $typed = $this->typedTaxPayment($payment, 'looked at');
                $this->assertPageSays((string) $this->post(route('sales.tax.payments.store'), $typed + ['action' => 'totals'])->assertOk()->getContent(), 'Tax collected, paid over 5.04', 'Other lines 1.65', 'Payment out of 1010 Checking 6.69');

                // BM174, tax-payment-over.
                $before = $this->rowsWritten();
                $over = $this->typedTaxPayment($attempt, 'over');
                $this->assertRefused($this->askToRecord($over, 'sales.tax.payments.store'), ['x-over' => 'Sales tax payable holds $5.04 on July 15, 2027; $1.65 of this payment is more. Put it on a line below if it is tax you did not collect.'], ['The payment wasn\'t recorded.', 'More than 2200 holds on July 15, 2027, by $1.65.'], array_diff_key($over, ['lines' => true]), 'more than is held');

                $question = (string) $this->askToRecord($typed, 'sales.tax.payments.store')->assertOk()->getContent();
                $this->assertStrictMarkup($question, 'the payment\'s question');
                $this->assertPageSays($question, 'Record this payment?', 'Tax agency Brindlewick Revenue Office', 'Amount $6.69', 'Covers April 1, 2027 to June 30, 2027', 'The tax collected, paid over, lowers 2200 Sales tax payable. It was never the business\'s income, so paying it is not an expense.', 'The other line, on 7010 Taxes and licenses, is the business\'s own cost.', 'It takes the next tax payment number when it is recorded.');
                $this->assertSame([['1010 Checking', 'Brindlewick Revenue Office', '', '6.69'], ['2200 Sales tax payableTax collected, paid over.', 'Brindlewick Revenue Office', '5.04', ''], ['7010 Taxes and licenses', 'Brindlewick Revenue Office', '1.65', '']], $this->tableRows($question, 'The lines it posts'));
                $this->assertSame($before, $this->rowsWritten());
                $seen[] = $key;
            }

            if ($key === 'tax-q2') {
                // BM151, tax-payment.
                $page = (string) $this->get(route('expenses.show', 21))->assertOk()->getContent();
                $this->assertStrictMarkup($page, 'the payment');
                $this->assertPageSays($page, 'Sales tax payment', 'Tax payment 21', 'Tax agency Brindlewick Revenue Office', 'Covers April 1, 2027 to June 30, 2027', 'Reference Q2-2027', 'Posted as J-0171');
                $this->assertSame([['2200 Sales tax payableTax collected, paid over.', '', '5.04'], ['7010 Taxes and licenses', 'Tax on INV-1056\'s parts, not collected', '1.65']], $this->tableRows($page, 'The lines of Tax payment 21'));

                // BM177, sales-tax-apr-jul: its name is a link, and the check is for the dates.
                $tax = (string) $this->get(route('sales.tax', ['from' => '2027-04-01', 'to' => '2027-07-31']))->assertOk()->getContent();
                $this->assertStringContainsString('<a class="entry-no" href="'.route('expenses.show', 21).'">Tax payment 21</a>, Brindlewick Revenue Office', $tax);
                $this->assertPageSays($tax, 'Less paid over by sales tax payments in these dates');
                $this->assertStringContainsString('"'.route('sales.tax.payments.create').'"', $tax, 'dates not over yet are no period to pay for');
                // The next payment starts with the agency paid last, and nothing left to pay over.
                $next = $this->formFields((string) $this->get(route('sales.tax.payments.create'))->getContent());
                $this->assertSame([(string) $this->customerIds['brindlewick'], ''], [$next['vendor'], $next['tax_paid_over']]);

                // More tax is held by now, but the quarter was paid for: it is not filled in twice.
                $this->collectTax(1000, '2027-07-15', 99);
                $paid = $this->formFields((string) $this->get(route('sales.tax.payments.create'))->getContent());
                $this->assertSame(['2027-04-01', ''], [$paid['tax_from'], $paid['tax_paid_over']]);
                $seen[] = $key;
            }
        });
        $this->assertSame(['exp-keyline-jul', 'tax-q2'], $seen);
    }

    public function test_a_payment_is_recorded_once_and_its_void_is_named_on_the_sales_tax_page(): void
    {
        $this->startExpenseBooks();
        $this->collectTax(504, '2027-05-01', 1);
        $form = $this->typedTaxPayment(['date' => '2027-05-10', 'vendor' => 'Keyline Parts Supply', 'paid_from' => '1010', 'method' => 'bank_transfer', 'reference' => 'Q1', 'memo' => null, 'tax_from' => '2027-01-01', 'tax_to' => '2027-03-31', 'tax_paid_over' => 504, 'lines' => []], 'tax');

        $yes = $this->formFields((string) $this->askToRecord($form, 'sales.tax.payments.store')->assertOk()->getContent()) + ['step' => 'confirm'];

        foreach ([1, 2] as $time) {
            $sent = $this->post(route('sales.tax.payments.store'), $yes)->assertRedirect(route('expenses.show', 1));
            $this->assertPageSays((string) $this->get((string) $sent->headers->get('Location'))->getContent(), $time === 1 ? 'Tax payment 1 was recorded, as' : 'This form was sent already.');
        }

        $payment = Expense::query()->sole();
        $this->assertSame([Expense::KIND_SALES_TAX_PAYMENT, 504, '2027-01-01', '2027-03-31'], [$payment->kind, $payment->amount_minor, substr((string) $payment->tax_from, 0, 10), substr((string) $payment->tax_to, 0, 10)]);
        $this->assertPageSays((string) $this->get(route('expenses.void', 1))->getContent(), 'A void cancels a recorded sales tax payment', 'Tax agency Keyline Parts Supply');
        $question = (string) $this->post(route('expenses.void.store', 1), ['key' => md5('void'), 'date' => '2027-05-10', 'reason' => 'Wrong bank'])->assertOk()->getContent();
        $this->post(route('expenses.void.store', 1), $this->formFields($question) + ['step' => 'confirm'])->assertRedirect(route('expenses.show', 1));
        $tax = (string) $this->get(route('sales.tax', ['from' => '2027-05-01', 'to' => '2027-05-10']))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('expenses.show', 1).'">Tax payment 1</a>', $tax);
        $this->assertStringContainsString('href="'.route('expenses.show', 1).'">Void of Tax payment 1</a>', $tax);
    }

    public function test_a_payment_is_refused_with_each_reason_on_its_field(): void
    {
        $this->startExpenseBooks();
        $this->collectTax(504, '2027-05-01', 1);
        $before = $this->rowsWritten();
        $html = (string) $this->askToRecord([], 'sales.tax.payments.store')->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The payment wasn\'t recorded.', 'Choose the tax agency the payment went to.', 'Give the first and the last day the payment covers, as whole dates such as 2027-04-01.', 'Choose the bank or card account it was paid from.', 'The payment has no tax paid over and no other line. Give one of them at least.', 'Give the tax paid over, or a line.');

        foreach (['x-vendor', 'x-date', 'x-money', 'x-tax-from', 'x-over'] as $field) {
            $this->assertStringContainsString("id=\"{$field}\"", $html);
        }

        $form = $this->typedTaxPayment(['date' => '2027-05-10', 'vendor' => 'Keyline Parts Supply', 'paid_from' => '1010', 'method' => null, 'reference' => null, 'memo' => null, 'tax_from' => '2027-04-01', 'tax_to' => '2027-03-31', 'tax_paid_over' => 504, 'lines' => []], 'refused');
        $cases = [
            [[], 'x-tax-from', 'The dates the payment covers end (March 31, 2027) before they start (April 1, 2027).'],
            [['tax_from' => '2027-01-01', 'tax_paid_over' => '-1.00'], 'x-over', ''],
            [['tax_from' => '2027-01-01', 'tax_paid_over' => 'some'], 'x-over', ''],
            [['tax_from' => '2027-01-01', 'date' => '2026-12-31'], 'x-date', 'so a sales tax payment can\'t be dated December 31, 2026.'],
            [['tax_from' => '2027-01-01', 'date' => '2027-04-30'], 'x-over', 'Sales tax payable holds $0.00 on April 30, 2027; $5.04 of this payment is more.'],
            [['tax_from' => '2027-01-01', 'tax_paid_over' => '', 'lines' => [1 => ['account' => (string) $this->accountId('6050'), 'amount' => '-1.00', 'memo' => '']]], 'x-over', 'The payment comes to −$1.00. It must be above $0.00.'],
        ];

        foreach ($cases as [$change, $field, $words]) {
            $html = (string) $this->askToRecord($change + $form, 'sales.tax.payments.store')->assertStatus(422)->getContent();
            $this->assertStringContainsString("href=\"#{$field}\"", $html, json_encode($change));
            $this->assertStrictMarkup($html, $field);
            $words === '' ?: $this->assertPageSays($html, $words);
            $kept = $this->formFields($html);
            $this->assertEquals($change, array_intersect_key($kept, $change));
        }

        $this->assertSame($before, $this->rowsWritten());
    }
}
