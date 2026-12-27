<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPayments;
use App\Bills\BillVoids;
use App\Bills\CheckNumbers;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\InvoicingSettings;
use App\Models\Contact;
use App\Models\CustomerRefund;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * App\Bills\CheckNumbers, the bills plan's section H and its ruling on the
 * check number: which checks count, which one leads, what is passed over, and
 * that a number used already is said and stops nothing.
 */
class CheckNumbersTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
        app(InvoicingSettings::class)->change(['start_date' => '2027-02-01']);
        // The ledger fixture has no document, so no check: only what a test writes is there.
        $this->assertNull($this->suggested());
    }

    private function suggested(string $code = '1010'): ?string
    {
        return app(CheckNumbers::class)->suggest($this->accountId($code));
    }

    /** An expense paid by check from checking. @param array<string, mixed> $fields */
    private function checkFor(?string $number, string $date = '2027-05-10', array $fields = []): void
    {
        $this->recordExpense($this->expenseForm($fields + ['expense_date' => $date, 'account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => $number]), 'check '.random_int(0, PHP_INT_MAX));
    }

    private function refundByCheck(string $number, string $date): CustomerRefund
    {
        $choir = (int) Contact::query()->where('name', 'Westbrook Community Choir')->value('id');
        app(CustomerPayments::class)->record(['contact_id' => $choir, 'payment_date' => '2027-05-02', 'amount_minor' => 10000, 'method' => 'check', 'reference' => '9900', 'account_id' => $this->accountId('1010'), 'memo' => null, 'applications' => [], 'keep_credit' => true], md5("held {$number}"));

        return app(CustomerRefunds::class)->pay($choir, ['refund_date' => $date, 'amount_minor' => 2500, 'account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => $number, 'memo' => null], md5("refund {$number}"));
    }

    public function test_the_check_dated_latest_leads_whatever_kind_it_is(): void
    {
        $this->checkFor('1300', '2027-05-03');
        $this->assertSame('1301', $this->suggested());
        // Dated later, though its number is lower and it is recorded after.
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-04', 'reference' => '1205', 'keep_credit' => true]), 'pay');
        $this->assertSame('1206', $this->suggested());
        // A refund to a customer.
        $this->refundByCheck('1240', '2027-05-06');
        $this->assertSame('1241', $this->suggested());
        // A sales tax payment.
        $this->collectTax(504, '2027-03-31', 1);
        $this->recordTaxPayment($this->taxForm(['expense_date' => '2027-05-07', 'method' => 'check', 'reference' => '1250']), 'tax');
        $this->assertSame('1251', $this->suggested());
        // Recorded last, dated before: it does not lead.
        $this->checkFor('1999', '2027-05-05');
        $this->assertSame('1251', $this->suggested());
        // A check dated ahead leads: the date is the one it carries.
        $this->checkFor('1260', '2027-05-20');
        $this->assertSame('1261', $this->suggested());
    }

    public function test_what_is_not_a_check_from_the_account_does_not_count(): void
    {
        $this->checkFor('1207', '2027-05-03');
        // From another account, by another method, with no number, and two that bring money in: a vendor's refund and a customer's check (9900).
        $this->checkFor('77', '2027-05-09', ['account_id' => $this->accountId('1020')]);
        $this->checkFor('8001', '2027-05-09', ['method' => 'bank_transfer']);
        $this->checkFor(null, '2027-05-09');
        $this->recordRefund($this->expenseForm(['expense_date' => '2027-05-09', 'account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => '5500']), 'refund');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-08']), 'credit');
        $this->refundCredit($this->creditRefundForm([[$credit, 500]], ['method' => 'check', 'reference' => '6600']), 'credit refund');
        $this->refundByCheck('1206', '2027-05-02');
        $this->assertSame(['1208', '78', null], [$this->suggested(), $this->suggested('1020'), $this->suggested('2010')]);
    }

    public function test_a_void_check_counts(): void
    {
        $this->checkFor('1207', '2027-05-03');
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-04', 'reference' => '1208', 'keep_credit' => true]), 'pay');
        $this->voidIt($payment);
        $this->assertSame('1209', $this->suggested());
    }

    public function test_a_reference_that_is_not_all_digits_is_passed_over(): void
    {
        foreach (['ACH-55', '#1300', '12 09', '1300a', "\u{0661}\u{0662}", '-5', '1.5'] as $day => $reference) {
            $this->checkFor($reference, '2027-05-0'.($day + 3));
        }

        $this->assertNull($this->suggested(), 'none to go by');
        // An earlier check leads when no later one has a number.
        $this->checkFor('1207', '2027-05-02');
        $this->assertSame('1208', $this->suggested());
    }

    public function test_of_several_on_one_date_the_largest_leads(): void
    {
        // As numbers: 999 is smaller than 1000, whichever comes first and of whatever kind.
        $this->checkFor('1000', '2027-05-04');
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-04', 'reference' => '999', 'keep_credit' => true]), 'pay');
        $this->checkFor('0998', '2027-05-04');
        $this->assertSame('1001', $this->suggested());
        $this->refundByCheck('1002', '2027-05-04');
        $this->assertSame('1003', $this->suggested());
    }

    public function test_the_latest_is_found_behind_more_references_than_are_read_at_a_time(): void
    {
        $this->checkFor('1207', '2027-05-03');

        for ($i = 0; $i < 101; $i++) {
            $this->checkFor("no number {$i}", '2027-05-04');
        }

        $this->assertSame('1208', $this->suggested());
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> */
    public static function numbers(): array
    {
        return [
            'one more' => ['1207', 1, '1208'],
            'over a ten' => ['1209', 1, '1210'],
            'one digit longer' => ['999', 1, '1000'],
            'zeros in front keep the width' => ['0099', 1, '0100'],
            'several' => ['1208', 95, '1303'],
            'zero' => ['0', 1, '1'],
            'longer than an integer' => ['99999999999999999999999', 2, '100000000000000000000001'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_the_number_after(string $number, int $by, string $after): void
    {
        $this->assertSame($after, CheckNumbers::after($number, $by));
    }

    public function test_a_number_used_already_is_said_and_stops_nothing(): void
    {
        $service = app(BillPayments::class);
        $form = fn (?string $number, array $fields = []): array => $this->billPaymentForm($fields + ['reference' => $number, 'keep_credit' => true]);
        $used = static fn (array $form): array => array_values(array_filter($service->preview($form)['notices'], static fn (string $notice): bool => str_starts_with($notice, 'Check ')));

        $this->checkFor('1207', '2027-05-03');
        $this->assertSame([[], []], [$used($form('1208')), $used($form(null))]);
        $this->assertSame(['Check 1207 is used on 1010 Checking already: Expense 1, May 3, 2027.'], $used($form('1207')));
        $this->assertSame(['Check 01207 is used on 1010 Checking already: Expense 1, May 3, 2027.'], $used($form('01207')), 'the same check with a zero in front');
        $this->assertSame([[], [], []], [$used($form('207')), $used($form('1207', ['account_id' => $this->accountId('1020')])), $used($form('1207', ['method' => 'bank_transfer']))]);

        // It is recorded all the same, and then named with the other; a refund to a customer too.
        $payment = $this->payBills($form('1207'), 'pay');
        $this->refundByCheck('1207', '2027-05-06');
        $this->assertSame(['Check 1207 is used on 1010 Checking already: Expense 1, May 3, 2027; Bill payment 1, May 10, 2027; Refund 1 to a customer, May 6, 2027.'], $used($form('1207')));
        $this->checkFor('1207', '2027-05-07');
        $this->assertStringEndsWith('; and 1 more.', $used($form('1207'))[0]);

        // Not digits: only the very same one.
        $this->checkFor('C-9', '2027-05-07');
        $this->assertSame([1, 0], [count($used($form('C-9'))), count($used($form('C-09')))]);

        // The copy of a voided payment is the same check, so its own original is not told of; the others still are.
        $copy = app(BillVoids::class)->voidAndCopy($payment, null, 'Wrong', md5('void'))->form;
        $this->assertStringNotContainsString('Bill payment', $used($copy)[0]);
    }

    public function test_the_payments_question_proposes_the_number(): void
    {
        $service = app(BillPayments::class);
        $this->assertNull($service->preview($this->billPaymentForm())['suggested_check'], 'no check to go by');
        $this->checkFor('1207', '2027-05-03');
        $asked = $service->preview($this->billPaymentForm());
        $this->assertNotSame([], $asked['refusals']);
        $this->assertSame('1208', $asked['suggested_check'], 'also when the form is refused');
        $this->assertNull($service->preview($this->billPaymentForm(['method' => 'cash']))['suggested_check']);
        $this->assertNull($service->preview([])['suggested_check']);
        $this->assertNull($service->preview($this->billPaymentForm(['account_id' => 9999]))['suggested_check']);
    }
}
