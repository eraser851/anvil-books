<?php

namespace Tests\Feature\Bills;

use App\Bills\VendorCreditRefunds;
use App\History\Action;
use App\Ledger\Reasons;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\VendorCreditDraw;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * What a vendor pays back of what it holds (App\Bills\VendorCreditRefunds):
 * what a refund writes and posts, every refusal, once only, and the form's
 * first proposal. Its void is SettlementVoidsTest's.
 */
class VendorCreditRefundsTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    public function test_a_refund_draws_on_a_credit_and_on_a_payments_rest(): void
    {
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $payment = $this->payBills($this->billPaymentForm(['keep_credit' => true]), 'in advance');
        $refund = $this->refundCredit($this->creditRefundForm([[$credit, 1500], [$payment, 1000], [$credit, 500], [$payment, 0]], ['reference' => 'ACH 7', 'memo' => 'Back', 'account_id' => $this->accountId('1020')]), 'refund')->refresh();

        $vendor = $this->vendor()->id;
        $this->assertSame([$vendor, 3000, 'bank_transfer', 'ACH 7', 'Back', md5('refund')], [$refund->contact_id, $refund->amount_minor, $refund->method, $refund->reference, $refund->memo, $refund->request_key]);
        $entry = LedgerEntry::query()->findOrFail($refund->entry_id);
        $this->assertSame(['vendor_credit_refund', 'vendor_credit_refund', 1, 'refunded', 'Credit refund 1 from Keyline Parts Supply, bank transfer ACH 7'], [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo]);
        $this->assertSame([['1020', 3000, $vendor, null], ['2100', -3000, $vendor, null]], $this->postedLines($entry->id));
        $this->assertSame([['credit', $credit->id, 2000], ['payment', $payment->id, 1000]], VendorCreditDraw::query()->orderBy('id')->get()->map(static fn (VendorCreditDraw $draw): array => [$draw->from_type, $draw->from_id, $draw->amount_minor])->all(), 'two rows of one credit are one draw');
        $this->assertSame([0, 4000], [$this->left($credit), $this->left($payment)]);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::VENDOR_CREDIT_REFUND_RECORDED)->where('subject_type', 'vendor_credit_refund')->where('subject_id', 1)->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_retired_vendor_pays_back_a_credit_carried_in(): void
    {
        $credit = $this->carryInACredit();
        Contact::query()->whereKey($this->vendor()->id)->update(['retired_at' => '2027-05-10 12:00:00']);
        $this->refundCredit($this->creditRefundForm([[$credit, 2000]]), 'refund');
        $this->assertSame(0, $this->left($credit));
        $this->assertTheBooksCheck();
    }

    public function test_the_same_form_sent_twice_is_one_refund(): void
    {
        $form = $this->creditRefundForm([[$this->recordCredit($this->creditForm(), 'credit'), 2000]]);
        $first = $this->refundCredit($form, 'form');
        $before = $this->rowsWritten();

        foreach ([$form, []] as $again) {
            $refund = $this->refundCredit($again, 'form');
            $this->assertSame([$first->id, false], [$refund->id, $refund->wasRecentlyCreated]);
        }

        $this->assertSame($before, $this->rowsWritten());
    }

    public function test_every_refusal_writes_nothing(): void
    {
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-08']), 'credit');
        $other = $this->recordCredit($this->creditForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]), 'other');
        $void = $this->recordCredit($this->creditForm(), 'void');
        $this->voidIt($void);
        $all = [[$credit, 2000]];
        $cases = [
            'no vendor' => [['contact_id' => null], $all, ['vendor_required']],
            'a date that is not one' => [['refund_date' => 'soon'], $all, ['date_invalid']],
            'before the start date' => [['refund_date' => '2027-04-30', 'amount_minor' => 100], [], ['before_payables_start', 'draws_not_equal_refund']],
            'nothing' => [['amount_minor' => 0], [], ['amount_not_above_zero']],
            'an expense account' => [['account_id' => $this->accountId('5010')], $all, ['account_not_money']],
            'no method' => [['method' => ''], $all, ['method_invalid']],
            'another vendor\'s credit' => [[], [[$other, 100]], ['credit_other_vendor']],
            'a void credit' => [[], [[$void, 100]], ['refund_over_credit']],
            'more than the credit' => [[], [[$credit, 2001]], ['refund_over_credit']],
            'more than the credit in two rows' => [[], [[$credit, 1000], [$credit, 1001]], ['refund_over_credit']],
            'below zero from one' => [['amount_minor' => 1000], [[$credit, 1000], [$credit, -1]], ['amount_not_above_zero']],
            'before the credit' => [['refund_date' => '2027-05-07'], $all, ['application_before_document_date']],
            'draws of less' => [['amount_minor' => 2100], $all, ['draws_not_equal_refund']],
            'draws of more' => [['amount_minor' => 1900], $all, ['draws_not_equal_refund']],
            'no draw' => [['amount_minor' => 100], [], ['draws_not_equal_refund']],
        ];

        foreach ($cases as $what => [$fields, $draws, $reasons]) {
            $this->assertRefusedFor($reasons, fn () => $this->refundCredit($this->creditRefundForm($draws, $fields), $what), $what);
        }

        $refused = $this->assertRefusedFor(['draws_not_equal_refund'], fn () => $this->refundCredit($this->creditRefundForm($all, ['amount_minor' => 2100]), 'words'));
        $this->assertStringContainsString('The credits it pays back add up to $20.00, $1.00 less than the refund of $21.00.', $refused->getMessage());
        LedgerAccount::query()->where('role', 'payables')->update(['role' => null]);
        $this->assertRefusedFor([Reasons::NO_PAYABLES_ACCOUNT], fn () => $this->refundCredit($this->creditRefundForm($all), 'no account'));
    }

    public function test_the_form_proposes_what_the_vendor_holds_oldest_first(): void
    {
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'keep_credit' => true]), 'in advance');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-04']), 'credit');
        $this->recordCredit($this->creditForm(['credit_date' => '2027-05-11']), 'tomorrow');
        $propose = fn (int $amount): array => app(VendorCreditRefunds::class)->proposeDraws($this->vendor()->id, '2027-05-10', $amount);
        $rows = static fn (array $proposal): array => [array_map(static fn (array $row): array => [$row['source']->label(), $row['left'], $row['amount_minor']], $proposal['rows']), $proposal['not_covered']];
        $this->assertSame([[[$credit->label(), 2000, 2000], [$payment->label(), 5000, 1000]], 0], $rows($propose(3000)));
        $this->assertSame([[[$credit->label(), 2000, 2000], [$payment->label(), 5000, 5000]], 1], $rows($propose(7001)));
        $this->assertSame([[[$credit->label(), 2000, 0], [$payment->label(), 5000, 0]], 0], $rows($propose(0)));
    }
}
