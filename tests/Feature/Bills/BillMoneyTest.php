<?php

namespace Tests\Feature\Bills;

use Anvil\Core\Money;
use App\Bills\BillMoney;
use App\Bills\PaymentsByVendor;
use App\Bills\VendorPage;
use App\Csv\CsvWriter;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\ExpenseRows;
use App\Expenses\MoneyOut;
use App\Expenses\PaidToVendors;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\VendorCreditRefund;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * Bills among the readings of money out and of a vendor (App\Bills\BillMoney,
 * BillCosts, PaymentsByVendor, VendorPage), on small books: payments of bills
 * count, refunds of vendors' credits lower, voids count nothing, bills and
 * credits themselves are never money out; every reading of it agrees; and the
 * pages that show these readings already show the right figures.
 */
class BillMoneyTest extends TestCase
{
    use AssertsStrictMarkup;
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    private static function may(mixed ...$more): ExpenseFilter
    {
        return new ExpenseFilter('2027-05-01', '2027-05-31', ...$more);
    }

    /**
     * May: Expense 1, $50.00 on the card to Keyline. Bill 1, $90.00 of Keyline's, and check 1210 for $100.00 on it, $10.00 kept, which
     * Keyline pays back. Bill 2, $30.00 of Cedar Lane's, paid by a payment that is void on June 2, and again on the card.
     *
     * @return array{again: BillPayment, void: BillPayment, check: BillPayment, refund: VendorCreditRefund, expense: Expense}
     */
    private function aMonth(): array
    {
        $cedar = $this->vendor('Cedar Lane Properties')->id;
        $expense = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-02']), 'expense');
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-02', 'total_minor' => 9000], [['5010', 10000], ['6030', -1000]]), 'keyline');
        $rent = $this->recordBill($this->billForm(['bill_date' => '2027-05-03', 'contact_id' => $cedar, 'total_minor' => 3000], [['6010', 3000]]), 'rent');
        $check = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-04', 'amount_minor' => 10000, 'reference' => '1210', 'keep_credit' => true], [[$bill, 9000]]), 'check');
        $refund = $this->refundCredit($this->creditRefundForm([[$check, 1000]], ['refund_date' => '2027-05-06']), 'refund');
        $void = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-07', 'contact_id' => $cedar, 'amount_minor' => 3000], [[$rent, 3000]]), 'void');
        $this->travelTo('2027-06-04 12:00:00');
        $this->voidIt($void, '2027-06-02');
        $again = $this->payBills($this->billPaymentForm(['payment_date' => '2027-06-03', 'contact_id' => $cedar, 'amount_minor' => 3000, 'account_id' => $this->accountId('2010'), 'method' => 'card'], [[$rent, 3000]]), 'again');

        return ['again' => $again, 'void' => $void, 'check' => $check, 'refund' => $refund, 'expense' => $expense];
    }

    /** @return list<array{string, int}> each row's label and amount */
    private static function labels(array $rows): array
    {
        return array_map(static fn (array $row): array => [$row['label'], $row['amount']->minor()], $rows);
    }

    /** @return list<list<string>> */
    private static function rows(string $csv): array
    {
        self::assertStringStartsWith(CsvWriter::BOM, $csv);

        return array_map(static fn (string $line): array => array_map(strval(...), str_getcsv($line, ',', '"', '')), explode("\r\n", rtrim(substr($csv, 3), "\r\n")));
    }

    public function test_every_reading_of_money_out_counts_payments_less_refunds_and_agrees(): void
    {
        $this->aMonth();
        $list = app(ExpenseList::class)->read(self::may());

        // $50.00 and $100.00 less $10.00; the void payment counts nothing though its void is June's.
        $this->assertSame([['Credit refund 1', -1000], ['Bill payment 1', 10000], ['Expense 1', 5000]], self::labels($list->rows));
        $this->assertSame([14000, 3, 1, 10000, -1000], [$list->total->minor(), $list->count, $list->voids, $list->ofBills['bill_payments']->minor(), $list->ofBills['credits_refunded']->minor()]);
        $this->assertSame([['5010', 5000]], array_map(static fn (array $row): array => [$row['account']->code, $row['amount']->minor()], $list->byAccount));
        $this->assertSame([['1010', 9000], ['2010', 5000]], array_map(static fn (array $row): array => [$row['account']->code, $row['amount']->minor()], $list->byMoneyAccount));
        $this->assertSame([14000], array_map(static fn (array $row): int => $row['amount']->minor(), $list->byVendor));
        $this->assertSame([3000, 14000], [app(MoneyOut::class)->on('2027-06-04')['this_month']['total']->minor(), app(MoneyOut::class)->on('2027-06-04')['last_month']['total']->minor()]);
        $this->assertSame(17000, ExpenseRows::total(new ExpenseFilter)->minor());

        $paid = app(PaidToVendors::class)->in(2027);
        $this->assertSame([['Cedar Lane Properties', 0, 3000, 3000], ['Keyline Parts Supply', 9000, 5000, 14000]], array_map(static fn (array $row): array => [$row['vendor'], $row['by_bank']->minor(), $row['by_card']->minor(), $row['total']->minor()], $paid['rows']));
        $this->assertSame(17000, $paid['total']->minor());

        $row = $list->rows[1];
        $this->assertSame(['bill_payment', 'Payment of bills', null, 0, 0, 'Keyline Parts Supply', '1210', null], [$row['kind'], $row['account_words'], $row['account'], $row['lines'], $row['receipts'], $row['vendor'], $row['reference'], $row['void_date']]);
        $this->assertSame([], app(ExpenseList::class)->voidedLater(self::may(showVoids: true)), 'the income statement never had it');
    }

    public function test_a_bill_a_credit_and_a_use_of_one_are_not_money_out(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->useOn($this->recordCredit($this->creditForm(), 'credit'), $bill, 2000, 'use');

        $this->assertSame([false, null, 0], [ExpenseRows::exist(), BillMoney::lastDate(), ExpenseRows::total(new ExpenseFilter)->minor()]);
        $this->assertSame([], app(PaidToVendors::class)->in(2027)['rows']);
    }

    public function test_the_filters_take_the_documents_of_bills_where_they_can(): void
    {
        $of = $this->aMonth();
        $list = fn (ExpenseFilter $filter): array => array_column(self::labels(app(ExpenseList::class)->read($filter)->rows), 0);

        $this->assertSame(['Bill payment 2', 'Credit refund 1', 'Bill payment 1', 'Expense 1'], $list(self::may(showVoids: true)));
        $this->assertSame(['Bill payment 1'], $list(self::may(kind: BillPayment::DOCUMENT_TYPE)));
        $this->assertSame(['Credit refund 1'], $list(self::may(kind: VendorCreditRefund::DOCUMENT_TYPE)));
        $this->assertSame(['Expense 1'], $list(self::may(kind: Expense::KIND_EXPENSE)));
        $this->assertSame(['Expense 1'], $list(self::may(lineAccountId: $this->accountId('5010'))));
        $this->assertSame(['Expense 1'], $list(self::may(noReceipt: true)));
        $this->assertSame(['Credit refund 1', 'Bill payment 1'], $list(self::may(moneyAccountId: $this->accountId('1010'))));
        $this->assertSame([], $list(self::may(contactId: $of['void']->contact_id)));
        $this->assertSame(['Bill payment 3'], $list(new ExpenseFilter(contactId: $of['void']->contact_id)));
        $this->assertSame([0, 0], [app(ExpenseList::class)->read(self::may(lineAccountId: $this->accountId('5010'), showVoids: true))->voids, app(ExpenseList::class)->read(self::may(noReceipt: true, showVoids: true))->voids]);
    }

    public function test_the_list_pages_over_both_tables_in_the_order_recorded(): void
    {
        $labels = [];

        for ($n = 1; $n <= 26; $n++) {
            $bill = $this->recordBill($this->billForm(['total_minor' => 100]), "bill {$n}");
            array_unshift($labels, $this->recordExpense($this->expenseForm(['amount_minor' => 100]), "expense {$n}")->label());
            array_unshift($labels, $this->payBills($this->billPaymentForm(['amount_minor' => 100], [[$bill, 100]]), "pay {$n}")->label());
        }

        [$first, $second] = [app(ExpenseList::class)->read(self::may()), app(ExpenseList::class)->read(self::may(), 2)];
        $this->assertSame([52, 2, 5200, 5200], [$first->count, $first->lastPage, $first->total->minor(), $second->total->minor()]);
        $this->assertSame($labels, array_column([...$first->rows, ...$second->rows], 'label'));
        $this->assertSame(array_reverse($labels), array_column(app(ExpenseList::class)->documents(self::may()), 'label'));
    }

    public function test_the_expenses_csv_has_a_row_for_each_of_them(): void
    {
        $this->aMonth();
        $rows = self::rows(app(ExpenseList::class)->csv(self::may(showVoids: true)));

        $this->assertSame(ExpenseList::CSV_HEADER, $rows[0]);
        $this->assertSame(['2027-05-02', 'Expense 1', 'expense'], array_slice($rows[1], 0, 3));
        $this->assertSame(['2027-05-04', 'Bill payment 1', 'bill_payment', '1210', 'Keyline Parts Supply', '1010 Checking', '', 'Payment of bills', '100.00', '', '', ''], $rows[2]);
        $this->assertSame(['2027-05-06', 'Credit refund 1', 'vendor_credit_refund', '', 'Keyline Parts Supply', '1010 Checking', '', 'Vendor credit refunded', '-10.00', '', '', ''], $rows[3]);
        $this->assertSame(['Bill payment 2', '30.00', '2027-06-02'], [$rows[4][1], $rows[4][8], $rows[4][11]]);
        $this->assertCount(4, self::rows(app(ExpenseList::class)->csv(self::may())), 'the void one is left out');
    }

    public function test_payments_by_vendor_and_their_csv_with_what_each_settles(): void
    {
        $of = $this->aMonth();
        $read = app(PaymentsByVendor::class);
        $minor = static fn (array $row): array => [$row['paid']->minor(), $row['refunded']->minor(), $row['net']->minor()];
        $may = $read->between('2027-05-01', '2027-05-31');
        $this->assertSame([['Keyline Parts Supply'], [[10000, 1000, 9000]], [10000, 1000, 9000]], [array_column($may['rows'], 'vendor'), array_map($minor, $may['rows']), $minor($may)]);
        $this->assertSame([[3000, 0, 3000], [10000, 1000, 9000]], array_map($minor, $read->between('2027-05-01', '2027-06-30')['rows']));

        $row = static fn (string $date, string $label, string $vendor, string $rest): array => str_getcsv("{$date},{$label},{$vendor},{$rest}", ',', '"', '');
        $rows = self::rows($read->csv('2027-05-01', '2027-06-30', true));
        $this->assertSame([
            PaymentsByVendor::CSV_HEADER,
            $row('2027-05-04', 'Bill payment 1', 'Keyline Parts Supply', '1010 Checking,check,1210,100.00,Bill 1,,90.00,,'),
            $row('2027-05-04', 'Bill payment 1', 'Keyline Parts Supply', '1010 Checking,check,1210,,Left as a credit,,10.00,,'),
            $row('2027-05-07', 'Bill payment 2', 'Cedar Lane Properties', '1010 Checking,check,,30.00,,,,,2027-06-02'),
            $row('2027-06-03', 'Bill payment 3', 'Cedar Lane Properties', '2010 Credit card,card,,30.00,Bill 2,,30.00,,'),
        ], $rows);
        $this->assertCount(4, self::rows($read->csv('2027-05-01', '2027-06-30')));

        // Taken off its bill, all of it is left as a credit.
        $this->takeOff($of['again']->applications()->firstOrFail(), '2027-06-04');
        $this->assertSame(['30.00', 'Left as a credit', '', '30.00'], array_slice(self::rows($read->csv('2027-06-01', '2027-06-30'))[1], 6, 4));
    }

    public function test_a_vendors_page_has_what_is_owed_held_bought_and_every_document(): void
    {
        $of = $this->aMonth();
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-06-04', 'number' => 'KC-9']), 'credit');
        $late = $this->recordBill($this->billForm(['bill_date' => '2027-05-08', 'due_date' => '2027-05-20', 'number' => 'K-8', 'total_minor' => 700]), 'late');
        $void = $this->recordBill($this->billForm(['bill_date' => '2027-05-09', 'total_minor' => 1300]), 'void bill');
        $this->voidIt($void, '2027-06-04');
        $page = app(VendorPage::class)->on($this->vendor(), '2027-01-01', '2027-12-31', '2027-06-04');

        $this->assertSame([700, 700, 1, 2000, -1300], [$page['owed_minor'], $page['overdue_minor'], $page['overdue_count'], $page['held_minor'], $page['total_minor']]);
        $this->assertSame([$late->label()], array_column($page['open_bills'], 'label'));
        $this->assertSame([['type' => 'credit', 'id' => $credit->id, 'label' => $credit->label(), 'date' => '2027-06-04', 'left_minor' => 2000]], $page['held']);
        $this->assertSame([14000, 0], [$page['paid_this_year']->minor(), $page['paid_last_year']->minor()]);

        // Bought: the expense's $50.00, the bills' $100.00, less $10.00 on 6030, and $7.00, less the credit's $20.00. No payment is in it.
        $this->assertSame([['5010', 13700], ['6030', -1000]], array_map(static fn (array $row): array => [$row['account']->code, $row['amount']->minor()], $page['by_account']));
        $this->assertSame(12700, $page['total']->minor());
        $this->assertSame([
            ['vendor_bill', 'Bill 1', '2027-05-02', null, 9000, 'paid', null],
            ['expense', 'Expense 1', '2027-05-02', 'card', 5000, null, null],
            ['bill_payment', 'Bill payment 1', '2027-05-04', 'check 1210', 10000, null, null],
            ['vendor_credit_refund', 'Credit refund 1', '2027-05-06', 'bank_transfer', 1000, null, null],
            ['vendor_bill', $late->label(), '2027-05-08', 'K-8', 700, 'overdue', null],
            ['vendor_bill', $void->label(), '2027-05-09', null, 1300, 'void', '2027-06-04'],
            ['vendor_credit', $credit->label(), '2027-06-04', 'KC-9', 2000, null, null],
        ], array_map(static fn (array $row): array => [$row['type'], $row['label'], $row['date'], $row['reference'], $row['amount_minor'], $row['status'], $row['void_date']], $page['documents']));
        $this->assertCount(1, app(VendorPage::class)->on($this->vendor(), '2027-06-01', '2027-06-30', '2027-06-04')['documents'], 'only those in the dates');

        // On an earlier day: the $10.00 was held, nothing was late.
        $page = app(VendorPage::class)->on($this->vendor(), '2027-01-01', '2027-12-31', '2027-05-05');
        $this->assertSame([0, 1000, $of['check']->label()], [$page['owed_minor'], $page['held_minor'], $page['held'][0]['label']]);
    }

    private function page(string $url): string
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    public function test_the_pages_that_show_money_out_show_it_with_bills(): void
    {
        $of = $this->aMonth();
        $home = $this->page(route('home'));
        $this->assertStringContainsString('Money out this month</p><strong>$30.00</strong><span class="stat-note">Last month $140.00</span>', $home);

        $list = $this->page(route('expenses', ['from' => '2027-05-01', 'to' => '2027-05-31', 'void' => '1']));
        $this->assertStringContainsString('<a class="entry-no" href="'.route('expenses.bills.payments.show', 1).'">Bill payment 1</a> <span class="doc-ref">Check 1210</span>', $list);
        $this->assertStringContainsString('data-label="Paid into">1010 Checking</td>', $list);
        $this->assertStringContainsString('<td data-label="Account">Vendor credit refunded</td>', $list);
        $this->assertStringContainsString('4 documents, 1 void', $list);
        $this->assertMatchesRegularExpression('~<dt>Total</dt><dd>140\.00</dd>~', $list);
        $this->assertStringNotContainsString(route('expenses.show', 2), $list, 'no link to an expense that is not it');
        $this->assertSame(1, substr_count($list, 'No receipt</span>'), 'only the expense wants one');

        $totals = $this->page(route('expenses.totals', ['year' => 2027]));
        $this->assertStringContainsString('170.00', $totals);

        $vendor = $this->page(route('expenses.vendors.show', ['contact' => $this->vendor(), 'from' => '2027-05-01', 'to' => '2027-05-31']));
        $this->assertStringContainsString('Bill payment 1', $vendor);
        $this->assertStringContainsString('150.00', $vendor);
        $this->assertStringContainsString('140.00', $vendor);
        $this->assertSame(1, $of['expense']->id);
    }

    public function test_with_bills_and_no_expense_the_pages_are_not_the_empty_ones(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->assertSame('expenses.empty', $this->get(route('expenses'))->original->name());
        $this->assertFalse($this->homeMoneyOut(), 'a bill is not money out');
        $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'pay');

        $this->assertStringContainsString('Bill payment 1', $this->page(route('expenses')));
        $this->assertTrue($this->homeMoneyOut());

        // A contact no longer marked a vendor keeps its page.
        Contact::query()->whereKey($this->vendor()->id)->update(['is_vendor' => false]);
        $this->assertStringContainsString('Bill payment 1', $this->page(route('expenses.vendors.show', $this->vendor())));
        $this->get(route('expenses.vendors.show', $this->customerOnly()))->assertNotFound();
    }

    private function homeMoneyOut(): bool
    {
        return $this->get(route('home'))->assertOk()->viewData('moneyOut') !== null;
    }

    public function test_the_years_offered_reach_the_latest_payment_of_a_bill(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->assertStringNotContainsString('<option value="2029"', $this->page(route('expenses.totals')));
        $this->payBills($this->billPaymentForm(['payment_date' => '2029-01-04'], [[$bill, 5000]]), 'ahead');
        $this->assertStringContainsString('<option value="2029"', $this->page(route('expenses.totals')));
        $this->assertSame('2029-01-04', BillMoney::lastDate());
        $this->assertSame(5000, Money::sum(array_column(app(PaidToVendors::class)->in(2029)['rows'], 'total'))->minor());
    }
}
