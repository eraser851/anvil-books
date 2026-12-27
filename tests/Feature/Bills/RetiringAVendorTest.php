<?php

namespace Tests\Feature\Bills;

use App\Contacts\Contacts;
use App\Ledger\Reasons;
use App\Models\Contact;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * A vendor that is owed something on its bills, or holds a credit, is not
 * retired (the bills plan's section J; App\Bills\BillSettlements::retireRefusals(),
 * asked by App\Contacts\Contacts::retire()), in the way a customer that owes
 * is not.
 */
class RetiringAVendorTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    private function retire(): Contact
    {
        return app(Contacts::class)->retire($this->vendor());
    }

    public function test_a_vendor_is_retired_when_nothing_is_owed_or_held(): void
    {
        [$one, $two] = [$this->recordBill($this->billForm(), 'one'), $this->carryInABill()];
        $refused = $this->assertRefusedFor([Reasons::VENDOR_HAS_BALANCE], fn () => $this->retire());
        $this->assertSame('Keyline Parts Supply wasn\'t retired. It is owed $130.00 on May 10, 2027, on Bill 1 and Bill 2. Record what is paid, then retire it.', $refused->refusals()[0]->sentence);

        $payment = $this->payBills($this->billPaymentForm(['amount_minor' => 9000, 'keep_credit' => true], [[$one, 5000]]), 'pay');
        $refused = $this->assertRefusedFor([Reasons::VENDOR_HAS_BALANCE], fn () => $this->retire());
        $this->assertStringContainsString('It is owed $80.00 on May 10, 2027, on Bill 2. It holds a credit of $40.00 too. Use its credit or record its refund, and record what is paid, then retire it.', $refused->getMessage());

        $this->useOn($payment, $two, 3000, 'use');
        $this->payBills($this->billPaymentForm([], [[$two, 5000]]), 'the rest');
        $refused = $this->assertRefusedFor([Reasons::VENDOR_HAS_BALANCE], fn () => $this->retire());
        $this->assertStringContainsString('It holds a credit of $10.00 on May 10, 2027. Use the credit on a bill or record its refund, then retire it.', $refused->getMessage());

        $this->refundCredit($this->creditRefundForm([[$payment, 1000]]), 'refund');
        $this->assertNotNull($this->retire()->retired_at);
    }

    public function test_what_is_recorded_for_a_later_day_holds_it_back_too(): void
    {
        // Paid from tomorrow: today it is owed.
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-20'], [[$bill, 5000]]), 'pay');
        $this->assertRefusedFor([Reasons::VENDOR_HAS_BALANCE], fn () => $this->retire());
        $this->travelTo('2027-05-20 12:00:00');

        // A bill of a day to come: nothing is owed today, and it will be.
        $later = $this->recordBill($this->billForm(['bill_date' => '2027-06-01']), 'later');
        $refused = $this->assertRefusedFor([Reasons::VENDOR_HAS_BALANCE], fn () => $this->retire());
        $this->assertStringContainsString('It is owed $50.00 on June 1, 2027, on Bill 2.', $refused->getMessage());
        $this->voidIt($later, '2027-06-01');
        $this->assertNotNull($this->retire()->retired_at);
    }

    public function test_what_only_the_ledger_holds_and_what_another_vendor_is_owed_do_not(): void
    {
        $this->recordBill($this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]), 'another\'s');
        $this->assertNotNull($this->retire()->retired_at);
        // The ledger still holds Cedar Lane's bills of December, which nobody carried in.
        $this->assertNotNull(app(Contacts::class)->retire($this->vendor('Cedar Lane Properties'))->retired_at);
    }
}
