<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPayments;
use App\Bills\PayablesSettings;
use App\History\Action;
use App\Ledger\Reasons;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * Paying bills (App\Bills\BillPayments), in the style of BillsTest: what a
 * payment writes and posts, over several bills, in part, with a rest kept and
 * in advance; every refusal; once only; and the form's first proposal. Its
 * void and its copy are SettlementVoidsTest's.
 */
class BillPaymentsTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    public function test_one_payment_settles_two_bills_and_keeps_the_rest(): void
    {
        $one = $this->recordBill($this->billForm(['bill_date' => '2027-05-04']), 'one');
        $two = $this->recordBill($this->billForm(['bill_date' => '2027-05-05', 'total_minor' => 8000]), 'two');
        $payment = $this->payBills($this->billPaymentForm(['amount_minor' => 12000, 'reference' => '1301', 'memo' => 'May', 'keep_credit' => '1'], [[$one, 5000], [$two, 6000]]), 'pay')->refresh();

        $vendor = $this->vendor()->id;
        $this->assertSame([$vendor, '2027-05-10', 12000, 'check', '1301', 'May', null, md5('pay'), 1], [
            $payment->contact_id, substr((string) $payment->payment_date, 0, 10), $payment->amount_minor, $payment->method, $payment->reference, $payment->memo, $payment->copied_from_bill_payment_id, $payment->request_key, $payment->id,
        ]);
        $entry = LedgerEntry::query()->findOrFail($payment->entry_id);
        $this->assertSame(['bill_payment', 'bill_payment', 1, 'paid', 'Bill payment 1 to Keyline Parts Supply, check 1301', '2027-05-10'], [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo, substr((string) $entry->entry_date, 0, 10)]);
        $this->assertSame([['1010', -12000, $vendor, null], ['2100', 12000, $vendor, null]], $this->postedLines($entry->id));
        $this->assertSame([[$one->id, 'payment', 1, 5000, '2027-05-10', md5('pay'), 1], [$two->id, 'payment', 1, 6000, '2027-05-10', md5('pay'), 2]], BillApplication::query()->orderBy('id')->get()
            ->map(static fn (BillApplication $row): array => [$row->vendor_bill_id, $row->from_type, $row->from_id, $row->amount_minor, substr((string) $row->applied_date, 0, 10), $row->request_key, $row->line_no])->all());

        $this->assertSame([0, 2000, 1000], [$this->owed($one), $this->owed($two), $this->left($payment)]);
        $this->assertSame([5000, 0], [$this->owed($one, '2027-05-09'), $this->left($payment, '2027-05-09')], 'the day before');
        $history = HistoryEntry::query()->where('action', Action::BILL_PAYMENT_RECORDED)->where('subject_type', 'bill_payment')->where('subject_id', 1)->sole();
        $this->assertSame([1000, $entry->number], [$history->new_values['kept_as_credit_minor'], $history->new_values['entry']]);
        $this->assertTheBooksCheck();
    }

    public function test_a_card_pays_a_bill_carried_in_and_a_contact_paid_in_advance_becomes_a_vendor(): void
    {
        $old = $this->carryInABill();
        $payment = $this->payBills($this->billPaymentForm(['account_id' => $this->accountId('2010'), 'amount_minor' => 8000, 'method' => 'card'], [[$old, 8000]]), 'card');
        $this->assertSame([['2010', -8000], ['2100', 8000]], array_map(static fn (array $line): array => array_slice($line, 0, 2), $this->postedLines($payment->entry_id)));
        $this->assertSame(0, $this->owed($old));

        $lodge = $this->customerOnly();
        $advance = $this->payBills($this->billPaymentForm(['contact_id' => $lodge->id, 'keep_credit' => true]), 'advance');
        $this->assertTrue(Contact::query()->findOrFail($lodge->id)->is_vendor);
        $this->assertSame([5000, 0], [$this->left($advance), BillApplication::query()->where('from_id', $advance->id)->count()]);
        $this->assertTheBooksCheck();
    }

    public function test_a_retired_vendor_is_still_paid(): void
    {
        // Retiring is refused while something is owed; a bill of a day to come was not there yet for one retired behind the app's back.
        $bill = $this->recordBill($this->billForm(), 'bill');
        Contact::query()->whereKey($this->vendor()->id)->update(['retired_at' => '2027-05-10 12:00:00']);
        $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'pay');
        $this->assertSame(0, $this->owed($bill));
    }

    public function test_the_same_form_sent_twice_is_one_payment(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $form = $this->billPaymentForm([], [[$bill, 5000]]);
        $first = $this->payBills($form, 'form');
        $before = $this->rowsWritten();
        // Whatever the form says now: the key answers before anything is asked of it.
        foreach ([$form, ['amount_minor' => 1] + $form, []] as $again) {
            $payment = $this->payBills($again, 'form');
            $this->assertSame([$first->id, false], [$payment->id, $payment->wasRecentlyCreated]);
        }

        $this->assertSame($before, $this->rowsWritten());
        $this->expectException(InvalidArgumentException::class);
        app(BillPayments::class)->record($form, 'no key');
    }

    public function test_every_refusal_writes_nothing(): void
    {
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-06']), 'bill');
        $other = $this->recordBill($this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]), 'other');
        $void = $this->recordBill($this->billForm(), 'void');
        $this->voidIt($void);
        $full = [[$bill, 5000]];
        $cases = [
            'no vendor' => [['contact_id' => null], $full, ['vendor_required']],
            'a vendor that is not there' => [['contact_id' => 99999], $full, ['unknown_contact']],
            'a date that is not one' => [['payment_date' => 'soon'], $full, ['date_invalid']],
            'before the start date' => [['payment_date' => '2027-04-30'], [], ['before_payables_start', 'leftover_not_kept_as_credit']],
            'in closed books' => [['payment_date' => '2026-12-31', 'keep_credit' => true], [], ['before_payables_start', 'date_in_closed_books']],
            'nothing paid' => [['amount_minor' => 0], [], ['amount_not_above_zero']],
            'below zero' => [['amount_minor' => -5000], [], ['amount_not_above_zero']],
            'an income account' => [['account_id' => $this->accountId('5010')], $full, ['account_not_money']],
            'no method' => [['method' => null], $full, ['method_invalid']],
            'a long reference and memo' => [['reference' => str_repeat('9', 101), 'memo' => str_repeat('m', 501)], $full, ['too_long', 'too_long']],
            'another vendor\'s bill' => [[], [[$other, 5000]], ['bill_other_vendor']],
            'a void bill' => [[], [[$void, 5000]], ['bill_void']],
            'more than the bill' => [['amount_minor' => 5001], [[$bill, 5001]], ['application_over_open_balance']],
            'more than the bill in two rows' => [['amount_minor' => 5001], [[$bill, 2500], [$bill, 2501]], ['application_over_open_balance']],
            'below zero on a bill' => [['keep_credit' => true], [[$bill, -1]], ['amount_not_above_zero']],
            'before the bill' => [['payment_date' => '2027-05-05'], $full, ['application_before_document_date']],
            'more on bills than was paid' => [['amount_minor' => 4999], $full, ['applications_over_payment']],
            'a rest that is not ticked' => [['amount_minor' => 5001], $full, ['leftover_not_kept_as_credit']],
            'no bill, and not ticked' => [[], [], ['leftover_not_kept_as_credit']],
            'a copy of nothing' => [['copied_from_bill_payment_id' => 77], $full, ['copy_link_not_allowed']],
        ];

        foreach ($cases as $what => [$fields, $bills, $reasons]) {
            $this->assertRefusedFor($reasons, fn () => $this->payBills($this->billPaymentForm($fields, $bills), $what), $what);
        }

        $form = ['applications' => [['vendor_bill_id' => 99999, 'amount_minor' => 5000]]] + $this->billPaymentForm();
        $this->assertRefusedFor(['bill_other_vendor'], fn () => $this->payBills($form, 'none'), 'a bill that is not there');
        $standing = $this->payBills($this->billPaymentForm([], $full), 'standing');
        $refused = $this->assertRefusedFor(['copy_link_not_allowed'], fn () => $this->payBills($this->billPaymentForm(['copied_from_bill_payment_id' => $standing->id, 'keep_credit' => true]), 'copy'));
        $this->assertStringContainsString('is not void, so both would count', $refused->getMessage());
    }

    public function test_what_is_refused_is_said_in_words(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->recordBill($this->billForm(), 'second');
        $say = fn (array $fields, array $bills): array => array_map(static fn ($of): array => [$of->sentence, $of->line], app(BillPayments::class)->preview($this->billPaymentForm($fields, $bills))['refusals']);

        $this->assertSame([['Bill 1 is owed $50.00 on May 10, 2027. $60.00 is $10.00 more.', 2]], $say(['amount_minor' => 6000], [[$bill, 0], [$bill, 6000]]), 'the row is the form\'s, with the row of nothing counted');
        $this->assertSame([['The payment is $10.00 more than the bills it pays. Tick "Keep the rest as a credit with this vendor", or change the amounts.', null]], $say(['amount_minor' => 6000], [[$bill, 5000]]));
        $this->assertSame([['The amounts on the bills add up to $50.00, $10.00 more than the payment of $40.00.', null]], $say(['amount_minor' => 4000], [[$bill, 5000]]));

        // What a later payment has of the bill already is not there to be paid with an earlier one.
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-12'], [[$bill, 5000]]), 'later');
        $this->assertSame([['Bill 1 is owed $0.00 on May 11, 2027, less what is applied to it later. $50.00 is $50.00 more.', 1]], $say(['payment_date' => '2027-05-11'], [[$bill, 5000]]));
    }

    public function test_with_no_start_date_or_no_payables_account_there_is_nothing_to_pay(): void
    {
        app(PayablesSettings::class)->setStartDate(null);
        $this->assertRefusedFor([Reasons::NO_PAYABLES_START_DATE], fn () => $this->payBills($this->billPaymentForm(['keep_credit' => true]), 'no start'));
        app(PayablesSettings::class)->setStartDate('2027-05-01');
        LedgerAccount::query()->where('role', 'payables')->update(['role' => null]);
        $this->assertRefusedFor([Reasons::NO_PAYABLES_ACCOUNT], fn () => $this->payBills($this->billPaymentForm(['keep_credit' => true]), 'no account'));
    }

    public function test_the_form_proposes_the_open_bills_oldest_due_first(): void
    {
        $late = $this->recordBill($this->billForm(['bill_date' => '2027-05-02', 'due_date' => '2027-05-30']), 'late');
        $soon = $this->recordBill($this->billForm(['bill_date' => '2027-05-04', 'due_date' => '2027-05-20']), 'soon');
        $sameDue = $this->recordBill($this->billForm(['bill_date' => '2027-05-03', 'due_date' => '2027-05-20']), 'the same due date');
        $this->recordBill($this->billForm(['bill_date' => '2027-05-11']), 'tomorrow');
        $this->voidIt($this->recordBill($this->billForm(['due_date' => '2027-05-12']), 'void'));
        $this->recordBill($this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]), 'another vendor');
        $this->payBills($this->billPaymentForm(['amount_minor' => 1000], [[$soon, 1000]]), 'some of it');

        $fill = fn (int $amount): array => app(BillPayments::class)->proposeFill($this->vendor()->id, '2027-05-10', $amount);
        $rows = static fn (array $proposal): array => [array_map(static fn (array $row): array => [$row['bill']->id, $row['owed'], $row['amount_minor']], $proposal['rows']), $proposal['left_over']];
        $before = $this->rowsWritten();
        $this->assertSame([[[$sameDue->id, 5000, 5000], [$soon->id, 4000, 2500], [$late->id, 5000, 0]], 0], $rows($fill(7500)));
        $this->assertSame([[[$sameDue->id, 5000, 5000], [$soon->id, 4000, 4000], [$late->id, 5000, 5000]], 600], $rows($fill(14600)));
        $this->assertSame([[[$sameDue->id, 5000, 0], [$soon->id, 4000, 0], [$late->id, 5000, 0]], 0], $rows($fill(-1)));
        $this->assertSame($before, $this->rowsWritten());

        // The proposal is a form that goes through.
        $form = $this->billPaymentForm(['amount_minor' => 14600, 'keep_credit' => true]);
        $form['applications'] = array_map(static fn (array $row): array => ['vendor_bill_id' => $row['bill']->id, 'amount_minor' => $row['amount_minor']], $fill(14600)['rows']);
        $payment = $this->payBills($form, 'pay');
        $this->assertSame([600, []], [$this->left($payment), $fill(0)['rows']]);
        $this->assertSame(2, BillPayment::query()->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_vendor_marked_by_the_payment_is_so_in_one_batch(): void
    {
        $lodge = $this->customerOnly();
        $payment = $this->payBills($this->billPaymentForm(['contact_id' => $lodge->id, 'keep_credit' => true]), 'advance');
        $batch = HistoryEntry::query()->where('subject_type', 'bill_payment')->where('subject_id', $payment->id)->value('batch');
        $this->assertSame(1, HistoryEntry::query()->where('batch', $batch)->where('subject_type', Action::SUBJECT_CONTACT)->count());
        $this->assertSame(0, VendorBill::query()->count());
    }
}
