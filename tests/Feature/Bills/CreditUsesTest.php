<?php

namespace Tests\Feature\Bills;

use App\Bills\BillSettlements;
use App\Bills\CreditUses;
use App\History\Action;
use App\Ledger\Lock;
use App\Models\BillApplication;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * Using what a vendor holds, and taking off a bill what was applied to it
 * (App\Bills\CreditUses): the rows, that nothing posts, every refusal, and
 * once only.
 */
class CreditUsesTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    public function test_a_payments_rest_and_a_credit_go_on_bills_and_nothing_posts(): void
    {
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-08', 'keep_credit' => true]), 'in advance');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-07']), 'credit');
        [$one, $two] = [$this->recordBill($this->billForm(), 'one'), $this->recordBill($this->billForm(['total_minor' => 1500]), 'two')];
        $entries = LedgerEntry::query()->count();

        $this->assertSame([['Vendor credit 1', 2000], ['Bill payment 1', 5000]], array_map(static fn (array $of): array => [$of['source']->label(), $of['left']], app(BillSettlements::class)->held($this->vendor()->id, '2027-05-10')), 'oldest first');
        $rows = app(CreditUses::class)->record($this->useForm([[$credit, $two, 1500], [$payment, $one, 0], [$credit, $one, 500], [$payment, $one, 4000]]), md5('use'));

        $this->assertSame([[$two->id, 'credit', 1500, 1], [$one->id, 'credit', 500, 2], [$one->id, 'payment', 4000, 3]], array_map(static fn (BillApplication $row): array => [$row->vendor_bill_id, $row->from_type, $row->amount_minor, $row->line_no], $rows), 'a row of nothing is left out');
        $this->assertSame([500, 0, 1000, 0], [$this->owed($one), $this->owed($two), $this->left($payment), $this->left($credit)]);
        $this->assertSame($entries, LedgerEntry::query()->count());
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::VENDOR_CREDIT_USED)->where('subject_type', 'bill_application')->where('subject_id', $rows[0]->id)->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_carried_in_credit_goes_on_a_carried_in_bill(): void
    {
        [$bill, $credit] = [$this->carryInABill(), $this->carryInACredit()];
        $this->useOn($credit, $bill, 2000, 'use');
        $this->assertSame([6000, 0], [$this->owed($bill), $this->left($credit)]);
        $this->assertTheBooksCheck();
    }

    public function test_the_same_form_sent_twice_is_one_use_and_another_forms_key_is_a_fault(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $payment = $this->payBills($this->billPaymentForm(['amount_minor' => 1000], [[$bill, 1000]]), 'pay');
        $form = $this->useForm([[$credit, $bill, 1000], [$credit, $bill, 500]]);
        $first = app(CreditUses::class)->record($form, md5('use'));
        $before = $this->rowsWritten();

        foreach ([$form, []] as $again) {
            $rows = app(CreditUses::class)->record($again, md5('use'));
            $this->assertSame(array_column($first, 'id'), array_column($rows, 'id'));
            $this->assertFalse($rows[0]->wasRecentlyCreated);
        }

        $this->takeOff($first[1], key: 'off');

        foreach (['pay', 'off'] as $key) {
            try {
                app(CreditUses::class)->record($form, md5($key));
                $this->fail("{$key}: a key of another form is a fault");
            } catch (LogicException $fault) {
                $this->assertStringContainsString('used by another form', $fault->getMessage());
            }
        }

        $this->assertSame($before['bill_applications'] + 1, BillApplication::query()->count());
        $this->assertSame(0, $this->left($payment));
    }

    public function test_every_refusal_of_a_use_writes_nothing(): void
    {
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-06']), 'bill');
        $small = $this->recordBill($this->billForm(['total_minor' => 100]), 'small');
        $corliss = $this->vendor('Corliss Fuel and Auto')->id;
        $otherBill = $this->recordBill($this->billForm(['contact_id' => $corliss]), 'other bill');
        $otherCredit = $this->recordCredit($this->creditForm(['contact_id' => $corliss]), 'other credit');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-08']), 'credit');
        [$voidBill, $voidCredit] = [$this->recordBill($this->billForm(), 'void bill'), $this->recordCredit($this->creditForm(), 'void credit')];
        $this->voidIt($voidBill);
        $this->voidIt($voidCredit);
        $one = [[$credit, $bill, 2000]];
        $cases = [
            'no vendor' => [['contact_id' => null], $one, ['vendor_required']],
            'a date that is not one' => [['applied_date' => 'soon'], $one, ['date_invalid']],
            'before the start date' => [['applied_date' => '2027-04-30'], [], ['before_payables_start', 'nothing_applied']],
            'nothing' => [[], [[$credit, $bill, 0]], ['nothing_applied']],
            'below zero' => [[], [[$credit, $bill, -1]], ['amount_not_above_zero']],
            'another vendor\'s bill' => [[], [[$credit, $otherBill, 100]], ['bill_other_vendor']],
            'another vendor\'s credit' => [[], [[$otherCredit, $bill, 100]], ['credit_other_vendor']],
            'a void bill' => [[], [[$credit, $voidBill, 100]], ['bill_void']],
            'a void credit' => [[], [[$voidCredit, $bill, 100]], ['application_over_credit']],
            'more than the bill' => [[], [[$credit, $small, 101]], ['application_over_open_balance']],
            'more than the credit' => [[], [[$credit, $bill, 2001]], ['application_over_credit']],
            'more than the credit in two rows' => [[], [[$credit, $bill, 1000], [$credit, $bill, 1001]], ['application_over_credit']],
            'before the credit' => [['applied_date' => '2027-05-07'], $one, ['application_before_document_date']],
            'before the bill and the credit' => [['applied_date' => '2027-05-05'], $one, ['application_before_document_date', 'application_before_document_date']],
        ];

        foreach ($cases as $what => [$fields, $uses, $reasons]) {
            $this->assertRefusedFor($reasons, fn () => app(CreditUses::class)->record($this->useForm($uses, $fields), md5($what)), $what);
        }

        foreach ([['from_type' => 'credit', 'from_id' => 99999], ['from_type' => 'expense', 'from_id' => 1], []] as $source) {
            $form = ['uses' => [$source + ['vendor_bill_id' => $bill->id, 'amount_minor' => 100]]] + $this->useForm([]);
            $this->assertRefusedFor(['credit_other_vendor'], static fn () => app(CreditUses::class)->record($form, md5('none')), 'a credit that is not there');
        }
    }

    public function test_what_is_left_is_measured_on_every_later_day_too(): void
    {
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-04']), 'credit');
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-04']), 'bill');
        $this->useOn($credit, $bill, 1500, 'later', '2027-05-09');
        $this->assertSame([2000, 500], [$this->left($credit, '2027-05-08'), $this->left($credit, '2027-05-09')]);
        $refused = $this->assertRefusedFor(['application_over_credit'], fn () => $this->useOn($credit, $bill, 501, 'before', '2027-05-06'));
        $this->assertStringContainsString('$5.00 is left of Vendor credit 1 on May 6, 2027, less what is taken from it later. $5.01 is $0.01 more.', $refused->getMessage());
        $this->useOn($credit, $bill, 500, 'before', '2027-05-06');
        $refused = $this->assertRefusedFor(['application_over_credit'], fn () => $this->useOn($credit, $bill, 1, 'again'));
        $this->assertStringContainsString('Nothing is left of Vendor credit 1 on May 10, 2027.', $refused->getMessage());
        $this->assertTheBooksCheck();
    }

    public function test_anything_applied_is_taken_off_and_can_be_used_again(): void
    {
        [$wrong, $right] = [$this->recordBill($this->billForm(), 'wrong'), $this->recordBill($this->billForm(), 'right')];
        $payment = $this->payBills($this->billPaymentForm([], [[$wrong, 5000]]), 'pay');
        $entries = LedgerEntry::query()->count();
        $application = BillApplication::query()->sole();
        $off = $this->takeOff($application, '2027-05-12', ' It was for the other one ');

        $this->assertSame([$wrong->id, 'payment', $payment->id, -5000, 'It was for the other one', $application->id, 1], [$off->vendor_bill_id, $off->from_type, $off->from_id, $off->amount_minor, $off->reason, $off->releases_application_id, $off->line_no]);
        $this->assertSame([0, 5000, 5000], [$this->owed($wrong, '2027-05-11'), $this->owed($wrong, '2027-05-12'), $this->left($payment, '2027-05-12')]);
        $this->useOn($payment, $right, 5000, 'use', '2027-05-12');
        $this->assertSame([0, 0, $entries], [$this->owed($right, '2027-05-12'), $this->left($payment, '2027-05-12'), LedgerEntry::query()->count()]);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::BILL_APPLICATION_TAKEN_OFF)->where('subject_id', $off->id)->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_credits_own_application_to_its_bill_and_one_to_a_retired_vendors_are_taken_off(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $credit = $this->recordCredit($this->creditForm(['vendor_bill_id' => $bill->id]), 'credit');
        Contact::query()->whereKey($this->vendor()->id)->update(['retired_at' => '2027-05-10 12:00:00']);
        $this->takeOff(BillApplication::query()->sole());
        $this->assertSame([5000, 2000], [$this->owed($bill), $this->left($credit)]);
        $this->assertTheBooksCheck();
    }

    public function test_it_is_taken_off_once(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'pay');
        $application = BillApplication::query()->sole();
        $first = $this->takeOff($application, key: 'form');
        $before = $this->rowsWritten();

        foreach (['form', 'another form'] as $key) {
            $again = $this->takeOff($application, key: $key);
            $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], $key);
        }

        $refused = $this->assertRefusedFor(['application_already_released'], fn () => $this->takeOff($application, reason: 'Another reason', key: 'other'));
        $this->assertStringContainsString('It was taken off already, on May 10, 2027: The wrong bill', $refused->getMessage());
        $this->assertSame(['application_already_released'], array_column(app(CreditUses::class)->refusalsOn($application, '2027-05-10'), 'reason'));
        $this->assertSame($before, $this->rowsWritten());

        foreach ([fn () => $this->takeOff($first), fn () => $this->takeOff($application, key: 'pay')] as $wrong) {
            try {
                $wrong();
                $this->fail('A row that takes one off is not taken off, and a payment\'s key is not a take-off\'s.');
            } catch (InvalidArgumentException) {
                $this->assertSame($before, $this->rowsWritten());
            }
        }
    }

    public function test_every_refusal_of_taking_off_is_said_before_it_too(): void
    {
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-04']), 'bill');
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-08'], [[$bill, 5000]]), 'pay');
        $application = BillApplication::query()->sole();
        $uses = app(CreditUses::class);
        $cases = [
            'no reason' => ['2027-05-10', '  ', ['reason_required']],
            'a long one' => ['2027-05-10', str_repeat('x', 201), ['too_long']],
            'before it was applied' => ['2027-05-07', 'Wrong', ['release_before_application']],
            'before the start date' => ['2027-04-30', 'Wrong', ['before_payables_start', 'release_before_application']],
        ];

        foreach ($cases as $what => [$date, $reason, $reasons]) {
            $this->assertRefusedFor($reasons, fn () => $this->takeOff($application, $date, $reason), $what);
            $this->assertSame($reasons, array_column($uses->refusalsOn($application, $date, $reason), 'reason'), $what);
        }

        $this->travelTo('2027-06-08 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $this->assertRefusedFor(['date_in_closed_books'], fn () => $this->takeOff($application, '2027-05-31'), 'closed');
        $this->assertSame([], $uses->refusalsOn($application, '2027-06-01'));
        // What was applied in the closed books is taken off in the open ones.
        $this->takeOff($application, '2027-06-01');
        $this->assertTheBooksCheck();
    }
}
