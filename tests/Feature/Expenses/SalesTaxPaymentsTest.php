<?php

namespace Tests\Feature\Expenses;

use App\Contacts\Contacts;
use App\Csv\CsvReader;
use App\History\Action;
use App\Http\Sales\SalesTaxCsv;
use App\Invoicing\SalesTaxSummary;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\HistoryEntry;
use LogicException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Recording a sales tax payment (App\Expenses\SalesTaxPayments): its two
 * parts, what it writes and posts, the balance it may not go above, its other
 * refusals; and what the sales tax summary, its page and its CSV say of it,
 * before it, after it and after its void.
 */
class SalesTaxPaymentsTest extends TestCase
{
    use ReadsBookPages;
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->collectTax(504, '2027-05-03', 1);
    }

    public function test_it_pays_over_the_tax_collected_and_puts_the_rest_on_its_other_lines(): void
    {
        $vendor = $this->vendor();
        $payment = $this->recordTaxPayment($this->taxForm(['reference' => 'Q1-2027', 'memo' => 'First quarter'], [['6050', 165, 'Tax not collected'], ['6040', -20, 'A credit']]), 'tax');

        $stored = Expense::query()->findOrFail($payment->id);
        $this->assertSame(
            ['sales_tax_payment', $vendor->id, $this->accountId('1010'), 649, '2027-01-01', '2027-03-31', 'First quarter', null, null],
            [$stored->kind, $stored->contact_id, $stored->account_id, $stored->amount_minor, substr((string) $stored->tax_from, 0, 10), substr((string) $stored->tax_to, 0, 10), $stored->memo, $stored->refunds_expense_id, $stored->copied_from_expense_id],
        );
        $this->assertSame(
            [[1, $this->accountId('2200'), 504, null], [2, $this->accountId('6050'), 165, 'Tax not collected'], [3, $this->accountId('6040'), -20, 'A credit']],
            $stored->lines()->get()->map(static fn (ExpenseLine $line): array => [$line->line_no, $line->account_id, $line->amount_minor, $line->memo])->all(),
        );

        $entry = $this->entryOf($stored);
        $this->assertSame(
            ['sales_tax_payment', 'sales_tax_payment', $stored->id, 'paid', "Tax payment {$stored->id}, Keyline Parts Supply, January 1, 2027 to March 31, 2027, bank transfer Q1-2027"],
            [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo],
        );
        $this->assertSame([['1010', -649, $vendor->id, null], ['2200', 504, $vendor->id, null], ['6050', 165, $vendor->id, 'Tax not collected'], ['6040', -20, $vendor->id, 'A credit']], $this->postedLines($entry->id));

        $history = HistoryEntry::query()->where('action', Action::SALES_TAX_PAYMENT_RECORDED)->sole();
        $this->assertSame([Action::SUBJECT_EXPENSE, $stored->id, '2027-01-01', '2027-03-31', $entry->number], [$history->subject_type, $history->subject_id, $history->new_values['tax_from'], $history->new_values['tax_to'], $history->new_values['entry']]);
    }

    public function test_a_payment_may_cover_a_single_day(): void
    {
        $payment = $this->recordTaxPayment($this->taxForm(['tax_from' => '2027-03-31', 'tax_to' => '2027-03-31']), 'one day')->fresh();
        $this->assertSame(['2027-03-31', '2027-03-31'], [substr((string) $payment?->tax_from, 0, 10), substr((string) $payment?->tax_to, 0, 10)]);
    }

    public function test_either_part_may_be_left_out_but_not_both(): void
    {
        $this->assertSame(504, $this->recordTaxPayment($this->taxForm(), 'only the tax')->amount_minor);

        foreach ([null, '', 0] as $index => $nothing) {
            $penalty = $this->recordTaxPayment($this->taxForm(['tax_paid_over_minor' => $nothing], [['6050', 2500, 'Late']]), "only a penalty {$index}");
            $this->assertSame([['1010', -2500], ['6050', 2500]], array_map(static fn (array $line): array => array_slice($line, 0, 2), $this->postedLines($penalty->entry_id)));
        }

        $this->assertRefusedFor(['no_lines'], fn () => $this->recordTaxPayment($this->taxForm(['tax_paid_over_minor' => null]), 'neither'));
    }

    public function test_the_tax_paid_over_is_at_most_what_sales_tax_payable_holds_on_its_date(): void
    {
        $this->collectTax(1000, '2027-05-20', 2);

        $refused = $this->assertRefusedFor(['tax_payment_over_payable'], fn () => $this->recordTaxPayment($this->taxForm(['tax_paid_over_minor' => 669]), 'over'));
        $this->assertSame('Sales tax payable holds $5.04 on May 10, 2027; $1.65 of this payment is more. Put it on a line below if it is tax you did not collect.', $refused->refusals()[0]->sentence);

        // The day before any was collected; one cent over; to the cent; then nothing is left on that date.
        $refused = $this->assertRefusedFor(['tax_payment_over_payable'], fn () => $this->recordTaxPayment($this->taxForm(['expense_date' => '2027-05-02']), 'too early'));
        $this->assertStringContainsString('holds $0.00 on May 2, 2027; $5.04 of this payment is more', $refused->refusals()[0]->sentence);
        $this->assertRefusedFor(['tax_payment_over_payable'], fn () => $this->recordTaxPayment($this->taxForm(['tax_paid_over_minor' => 505]), 'a cent over'));
        $this->recordTaxPayment($this->taxForm(), 'all of it');
        $this->assertRefusedFor(['tax_payment_over_payable'], fn () => $this->recordTaxPayment($this->taxForm(['tax_paid_over_minor' => 1]), 'again'));

        // Dated after more is collected, that may be paid too; and once the account is below zero, all of a payment is more.
        $this->recordTaxPayment($this->taxForm(['expense_date' => '2027-05-20', 'tax_paid_over_minor' => 1000]), 'later');
        $this->collectTax(-300, '2027-05-21', 3);
        $refused = $this->assertRefusedFor(['tax_payment_over_payable'], fn () => $this->recordTaxPayment($this->taxForm(['expense_date' => '2027-05-21', 'tax_paid_over_minor' => 200]), 'below zero'));
        $this->assertStringContainsString('$2.00 of this payment is more', $refused->refusals()[0]->sentence);
    }

    public function test_every_other_refusal_writes_nothing(): void
    {
        $retired = $this->vendor('Corliss Fuel and Auto');
        app(Contacts::class)->retire($retired);
        $cases = [
            'no agency' => [['contact_id' => null], [], ['vendor_required'], 'Choose the tax agency'],
            'no such agency' => [['contact_id' => 999999], [], ['unknown_contact'], ''],
            'a retired agency' => [['contact_id' => $retired->id], [], ['vendor_retired'], 'takes no new payment'],
            'no first day' => [['tax_from' => null], [], ['tax_period_invalid'], 'Give the first and the last day'],
            'a last day that is not a date' => [['tax_to' => '2027-02-30'], [], ['tax_period_invalid'], 'Give the first and the last day'],
            'turned around' => [['tax_from' => '2027-03-31', 'tax_to' => '2027-01-01'], [], ['tax_period_invalid'], 'end (January 1, 2027) before they start (March 31, 2027)'],
            'closed books' => [['expense_date' => '2026-12-31'], [], ['date_in_closed_books'], 'so a sales tax payment can\'t be dated'],
            'paid from an expense account' => [['account_id' => $this->accountId('6040')], [], ['account_not_money'], ''],
            'no such method' => [['method' => 'barter'], [], ['method_invalid'], ''],
            'a long reference' => [['reference' => str_repeat('x', 101)], [], ['too_long'], ''],
            'tax below zero' => [['tax_paid_over_minor' => -1], [], ['amount_not_above_zero'], 'can\'t be below zero'],
            'tax that can\'t be read' => [['tax_paid_over_minor' => 'five'], [], ['amount_invalid'], 'paid over'],
            'tax too large' => [['tax_paid_over_minor' => 100_000_000_000_000], [], ['amount_too_large'], ''],
            'sales tax payable on another line' => [[], [['2200', 100]], ['account_not_allowed_on_expense'], 'Give it as the tax collected, paid over, not as another line.'],
            'receivables on another line' => [[], [['1200', 100]], ['account_not_allowed_on_expense'], ''],
            'a line of zero' => [[], [['6050', 0]], ['zero_line'], ''],
            'a line with no amount' => [[], [['6050', null]], ['amount_invalid'], 'Line 1 has no amount'],
            'a total of zero' => [[], [['6050', -504]], ['amount_not_above_zero'], ''],
            'too many lines' => [[], array_fill(0, 100, ['6050', 1]), ['too_many_lines'], 'the tax paid over included'],
        ];

        foreach ($cases as $what => [$fields, $others, $reasons, $words]) {
            $form = $this->taxForm($fields, $others);
            $refused = $this->assertRefusedFor($reasons, fn () => $this->recordTaxPayment($form, $what), $what);
            $this->assertStringContainsString($words, $refused->refusals()[0]->sentence, $what);
        }

        // Ninety-nine other lines and the tax are a hundred.
        $this->assertSame(603, $this->recordTaxPayment($this->taxForm([], array_fill(0, 99, ['6050', 1])), 'a hundred lines')->amount_minor);
    }

    public function test_the_same_form_sent_twice_pays_once_and_a_contact_paid_becomes_a_vendor(): void
    {
        $contact = $this->customerOnly();
        $form = $this->taxForm(['contact_id' => $contact->id]);
        $first = $this->recordTaxPayment($form, 'form');
        $this->assertTrue($contact->fresh()?->is_vendor);
        $before = $this->rowsWritten();

        // Nothing is left to pay over, so a second form would be refused; the same form is answered.
        $again = $this->recordTaxPayment($form, 'form');
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame($before, $this->rowsWritten());

        $this->expectException(LogicException::class);
        $this->recordExpense($this->expenseForm(), 'form');
    }

    public function test_the_summary_lists_a_payment_by_its_own_date_and_its_void_by_the_voids(): void
    {
        $summary = fn (string $from, string $to): array => array_intersect_key(app(SalesTaxSummary::class)->between($from, $to), array_flip(['paid_over', 'paid_over_total', 'balance_before', 'account_moved_by_documents', 'account_moved_by_payments', 'account_moved_by_other_entries', 'account_moved', 'balance', 'agrees']));
        $figures = static fn (array $summary): array => array_values(array_diff_key($summary, ['paid_over' => true]));

        // Before: five dollars and four cents, by an entry of its own.
        $this->assertSame([0, 0, 0, 0, 504, 504, 504, true], $figures($summary('2027-05-01', '2027-05-31')));

        $payment = $this->recordTaxPayment($this->taxForm([], [['6050', 165]]), 'tax');
        $may = $summary('2027-05-01', '2027-05-31');
        $row = ['payment' => "Tax payment {$payment->id}", 'date' => '2027-05-10', 'agency' => 'Keyline Parts Supply', 'covers' => ['2027-01-01', '2027-03-31'], 'paid_over' => 504, 'other_lines' => 165, 'total' => 669, 'entry' => $this->entryOf($payment)->number];
        $this->assertSame([$row], $may['paid_over']);
        $this->assertSame([504, 0, 0, 504, 504, 0, 0, true], $figures($may));

        // The dates it covers show none of it; neither do the days before and after it.
        $this->assertSame([], $summary('2027-01-01', '2027-03-31')['paid_over']);
        $this->assertSame([], $summary('2027-05-01', '2027-05-09')['paid_over']);
        $this->assertSame([], $summary('2027-05-11', '2027-05-31')['paid_over']);

        // Voided in June: May keeps the payment, and June gives it back.
        $this->travelTo('2027-06-02 12:00:00');
        $void = $this->voidOf($payment, '2027-06-02');
        $this->assertSame($may, $summary('2027-05-01', '2027-05-31'));
        $june = $summary('2027-06-01', '2027-06-30');
        $this->assertSame([array_replace($row, ['payment' => "Void of Tax payment {$payment->id}", 'date' => '2027-06-02', 'paid_over' => -504, 'other_lines' => -165, 'total' => -669, 'entry' => $void->reversal?->number])], $june['paid_over']);
        $this->assertSame([-504, 0, 0, -504, 0, 504, 504, true], $figures($june));
        $both = $summary('2027-05-01', '2027-06-30');
        $this->assertCount(2, $both['paid_over']);
        $this->assertSame([0, 0, 0, 0, 504, 504, 504, true], $figures($both));

        // Paid again, once the void has given it back.
        $this->recordTaxPayment($this->taxForm(['expense_date' => '2027-06-02']), 'again');
        $this->assertSame(0, $summary('2027-06-01', '2027-06-30')['balance']);
    }

    public function test_the_page_and_the_csv_show_what_was_paid_over(): void
    {
        $page = fn (): string => (string) $this->get(route('sales.tax', ['from' => '2027-05-01', 'to' => '2027-05-31']))->assertOk()->getContent();
        $this->assertPageSays($page(), 'Paid over', 'No sales tax payment is dated in these dates.', 'Less paid over by sales tax payments in these dates 0.00', '2200 on May 31, 2027 5.04');

        $payment = $this->recordTaxPayment($this->taxForm([], [['6050', 165]]), 'tax');
        $number = $this->entryOf($payment)->number;
        $html = $page();
        $this->assertStrictMarkup($html, 'the summary with a payment');
        $this->assertSame([["Tax payment {$payment->id}, Keyline Parts Supply ({$number})", 'May 10, 2027', 'Jan 1, 2027 to Mar 31, 2027', '5.04', '1.65', '6.69']], $this->tableRows($html, 'The sales tax payments dated in these dates'));
        $this->assertPageSays($html, 'Less paid over by sales tax payments in these dates (5.04)', '2200 moved in all 0.00', '2200 before these dates 0.00', '2200 on May 31, 2027 0.00', SalesTaxSummary::WHAT_ANVIL_DOES_NOT_DO, SalesTaxSummary::HOW_PAYMENTS_COUNT);

        $summary = app(SalesTaxSummary::class);
        $rows = array_values((new CsvReader)->read(SalesTaxCsv::contents($summary->between('2027-05-01', '2027-05-31'), $summary->byMonth('2027-05-01', '2027-05-31'))));
        $this->assertContains(['2027-05-01 to 2027-05-31', '', "2200 Sales tax payable paid over by Tax payment {$payment->id}, 2027-05-10, {$number}, to Keyline Parts Supply", '', '', '', '-5.04'], $rows);
        $this->assertContains(['2027-05-01 to 2027-05-31', '', '2200 Sales tax payable moved in all', '', '', '', '0.00'], $rows);
    }
}
