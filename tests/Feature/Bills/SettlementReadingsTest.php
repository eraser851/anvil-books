<?php

namespace Tests\Feature\Bills;

use App\Banking\BankRecordings;
use App\Banking\RecordAs;
use App\Bills\BillPaymentReading;
use App\Bills\BillVoids;
use App\Bills\CreditRefundReading;
use App\Bills\CreditUses;
use App\Bills\VendorCreditReading;
use App\Expenses\Receipts;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BillPayment;
use App\Models\Receipt;
use App\Models\VendorCreditRefund;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsBillsFromBankLines;
use Tests\TestCase;

/**
 * One payment of bills (App\Bills\BillPaymentReading), one vendor's credit
 * (VendorCreditReading) and one refund of a credit (CreditRefundReading), each
 * read whole with what can be done with it, on small books with a bank. The
 * fixture's own are read in BillsFixtureReadingsTest.
 */
class SettlementReadingsTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsBillsFromBankLines;
    use RunsOnEngines;

    private const TODAY = '2027-05-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillsAtTheBank();
    }

    /** @param array{allowed: bool, refusals: list<Refusal>} $action @return list<string> its reasons, none when it is allowed */
    private function reasons(array $action): array
    {
        $this->assertSame($action['refusals'] === [], $action['allowed']);

        return array_map(static fn (Refusal $refusal): string => $refusal->reason, $action['refusals']);
    }

    /** @param array<string, mixed> $page @return list<array{string, string, int, bool, bool}> date, bill, amount, by its own form, stands */
    private static function settledOn(array $page): array
    {
        return array_map(static fn (array $row): array => [$row['date'], $row['bill']->label(), $row['amount']->minor(), $row['own_form'], $row['stands']], $page['settled']);
    }

    /** @return array{int, int, int, int, int} */
    private static function amounts(array $page): array
    {
        return array_values($page['figures']);
    }

    public function test_a_payment_whose_rest_was_used_taken_off_and_paid_back(): void
    {
        [$one, $two] = [$this->billOf(5000), $this->billOf(3000, '2027-05-06')];
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'amount_minor' => 9000, 'reference' => '1210', 'keep_credit' => true], [[$one, 5000]]), 'pay');
        $use = $this->useOn($payment, $two, 2500, 'use', '2027-05-07');
        $reading = app(BillPaymentReading::class);
        $before = $this->rowsWritten();
        $page = $reading->on($payment->id, self::TODAY);

        $this->assertSame([$payment->id, self::TODAY, 'check 1210', 'Keyline Parts Supply', '1010', $payment->entry_id], [$page['document']->id, $page['on'], $page['words'], $page['document']->contact->name, $page['document']->account->code, $page['entry']->id]);
        $this->assertSame([9000, 4000, 7500, 0, 1500], self::amounts($page));
        $this->assertSame([['2027-05-06', 'Bill 1', 5000, true, true], ['2027-05-07', 'Bill 2', 2500, false, true]], self::settledOn($page));
        $this->assertSame([[], []], array_map(fn (array $row): array => $this->reasons($row['take_off']), $page['settled']));
        $this->assertSame([[], null, null, []], [$page['refunds'], $page['void'], $page['copied_from'], $page['copies']]);
        $this->assertSame(['matches' => [], 'start' => null, 'returned' => null], $page['bank']);
        $this->assertSame([[], [], []], [$this->reasons($page['actions']['use_credit']), $this->reasons($page['actions']['refund_credit']), $this->reasons($page['actions']['void'])]);
        $this->assertSame($before, $this->rowsWritten(), 'reading writes nothing');

        // The use is taken off, and the vendor pays back some of the rest: twice, the first refund void since.
        app(CreditUses::class)->takeOff($use, '2027-05-08', 'The wrong bill', md5('off'));
        $first = $this->refundCredit($this->creditRefundForm([[$payment, 1000]], ['refund_date' => '2027-05-08']), 'first');
        $this->voidIt($first, '2027-05-09');
        $second = $this->refundCredit($this->creditRefundForm([[$payment, 4000]], ['refund_date' => '2027-05-09']), 'second');
        $page = $reading->on($payment, self::TODAY);
        $this->assertSame([9000, 4000, 5000, 4000, 0], self::amounts($page));
        $this->assertSame([['2027-05-06', 'Bill 1', 5000, true, true], ['2027-05-07', 'Bill 2', 2500, false, false], ['2027-05-08', 'Bill 2', -2500, false, false]], self::settledOn($page));
        $this->assertSame([null, 'The wrong bill', null], [$page['settled'][1]['take_off'], $page['settled'][2]['reason'], $page['settled'][2]['take_off']]);
        $this->assertSame([[$first->id, '2027-05-08', 1000, '2027-05-09', false], [$second->id, '2027-05-09', 4000, null, true]], array_map(static fn (array $row): array => [$row['document']->id, $row['date'], $row['amount']->minor(), $row['void_date'], $row['stands']], $page['refunds']));
        $this->assertSame([Reasons::APPLICATION_OVER_CREDIT], $this->reasons($page['actions']['use_credit']));
        $this->assertSame('Nothing is left of Bill payment 1 on May 10, 2027.', $page['actions']['use_credit']['refusals'][0]->sentence);
        $this->assertSame([[Reasons::REFUND_OVER_CREDIT], [Reasons::CREDIT_WAS_REFUNDED]], [$this->reasons($page['actions']['refund_credit']), $this->reasons($page['actions']['void'])]);

        // On the day before, the first refund stood and the second was not there.
        $page = $reading->on($payment, '2027-05-08');
        $this->assertSame([[9000, 4000, 5000, 1000, 3000], [true]], [self::amounts($page), array_column($page['refunds'], 'stands')]);
        // Before its own date it is read on that.
        $this->assertSame(['2027-05-06', 1], [$reading->on($payment, '2027-05-01')['on'], count($reading->on($payment, '2027-05-01')['settled'])]);
    }

    public function test_a_void_payment_and_its_copy(): void
    {
        $bill = $this->billOf(5000);
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'amount_minor' => 6000, 'keep_credit' => true], [[$bill, 5000]]), 'pay');
        $made = app(BillVoids::class)->voidAndCopy($payment, '2027-05-08', 'The wrong account', md5('void'));
        $copy = $this->payBills(['account_id' => $this->accountId('1020')] + $made->form, 'copy');
        $page = app(BillPaymentReading::class)->on($payment, self::TODAY);

        $this->assertSame([6000, 1000, 0, 0, 0], self::amounts($page));
        $this->assertSame([['2027-05-06', 'Bill 1', 5000, true, false], ['2027-05-08', 'Bill 1', -5000, false, false]], self::settledOn($page));
        $this->assertSame(['2027-05-08', 'The wrong account', $made->void->reversal_entry_id, 1], [$page['void']['date'], $page['void']['reason'], $page['void']['entry']->id, $page['void']['row']->voided_by]);
        $this->assertSame([null, [$copy->id]], [$page['copied_from'], array_map(static fn (BillPayment $of): int => $of->id, $page['copies'])]);
        $this->assertSame([[Reasons::APPLICATION_OVER_CREDIT], [Reasons::REFUND_OVER_CREDIT], [Reasons::ALREADY_VOID]], array_values(array_map($this->reasons(...), $page['actions'])));
        $this->assertSame('Bill payment 1 was voided on May 8, 2027, so nothing is left of it.', $page['actions']['use_credit']['refusals'][0]->sentence);
        $page = app(BillPaymentReading::class)->on($copy, self::TODAY);
        $this->assertSame([$payment->id, [], 1000], [$page['copied_from']->id, $page['copies'], $page['figures']['left_minor']]);
        // Its rest has nothing to go on: the only bill is paid. The vendor can still pay it back.
        $this->assertSame([[Reasons::APPLICATION_OVER_OPEN_BALANCE], [], []], array_values(array_map($this->reasons(...), $page['actions'])));
        $this->assertSame('Nothing is owed on a bill of Keyline Parts Supply on May 10, 2027, so there is nothing to use it on.', $page['actions']['use_credit']['refusals'][0]->sentence);

        // In closed books each action says so.
        $this->travelTo('2027-06-05 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $page = app(BillPaymentReading::class)->on($copy, '2027-05-31');
        $this->assertSame([[Reasons::DATE_IN_CLOSED_BOOKS], [Reasons::DATE_IN_CLOSED_BOOKS], [Reasons::DATE_IN_CLOSED_BOOKS]], array_values(array_map($this->reasons(...), $page['actions'])));
        $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS], $this->reasons($page['settled'][0]['take_off']));
    }

    public function test_what_the_bank_has_of_a_payment_and_of_a_refund_and_one_it_returned(): void
    {
        [$out, $in, $back] = $this->bankLines([['2027-05-05', -5000], ['2027-05-06', 2000], ['2027-05-08', 5000]]);
        $made = app(BankRecordings::class)->record($out, RecordAs::BillPayment, $this->fieldsOfBills(RecordAs::BillPayment, -5000), 0);
        $payment = $this->madeOf($made);
        $refund = $this->madeOf($returned = app(BankRecordings::class)->record($in, RecordAs::VendorCreditRefund, $this->fieldsOfBills(RecordAs::VendorCreditRefund, 2000), 0));
        $page = app(BillPaymentReading::class)->on($payment, self::TODAY);
        $of = static fn (array $page): array => array_map(static fn (array $row): array => [$row['match']->id, $row['dates'], $row['reconciled_through']], $page['bank']['matches']);

        $this->assertSame([[[$made->id, ['2027-05-05'], null]], null, null], [$of($page), $page['bank']['start'], $page['bank']['returned']]);
        $this->assertSame([Reasons::ENTRY_MATCHED], $this->reasons($page['actions']['void']));
        $this->assertSame('This is matched to the bank\'s line of May 5, 2027. Take the match off first.', $page['actions']['void']['refusals'][0]->sentence);
        $page = app(CreditRefundReading::class)->on($refund, self::TODAY);
        $this->assertSame([[$returned->id, ['2027-05-06'], null]], $of($page));
        $this->assertSame([Reasons::ENTRY_MATCHED], $this->reasons($page['actions']['void']));

        // The bank gives the payment back: void on that line's date, and the match of the void says it was the bank.
        $match = $this->bankReturns($back, $payment);
        $page = app(BillPaymentReading::class)->on($payment, self::TODAY);
        $this->assertSame(['2027-05-08', $match->id, [$made->id]], [$page['void']['date'], $page['bank']['returned']->id, array_map(static fn (array $row): int => $row['match']->id, $page['bank']['matches'])]);
    }

    public function test_a_credit_for_a_bill_and_one_carried_in(): void
    {
        [$bill, $other] = [$this->billOf(5000), $this->billOf(3000, '2027-05-06')];
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'amount_minor' => 4000], [[$bill, 4000]]), 'pay');
        // $10.00 of it is all its bill was still owed; the rest is left with the vendor.
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-07', 'number' => 'KC-9', 'vendor_bill_id' => $bill->id, 'total_minor' => 2500], [['5010', 2000], ['6030', 500]]), 'credit');
        $use = $this->useOn($credit, $other, 1500, 'use', '2027-05-08');
        $reading = app(VendorCreditReading::class);
        $before = $this->rowsWritten();
        $page = $reading->on($credit->id, self::TODAY);

        $this->assertSame([$credit->id, self::TODAY, 'KC-9', $bill->id, $credit->entry_id], [$page['document']->id, $page['on'], $page['document']->number, $page['bill']->id, $page['entry']->id]);
        $this->assertSame([['5010', 2000], ['6030', 500]], array_map(static fn ($line): array => [$line->account->code, $line->amount_minor], $page['lines']));
        $this->assertSame([2500, 1500, 2500, 0, 0], self::amounts($page));
        $this->assertSame([['2027-05-07', 'Bill 1', 1000, true, true], ['2027-05-08', 'Bill 2', 1500, false, true]], self::settledOn($page));
        $this->assertSame([[Reasons::APPLICATION_OVER_CREDIT], [Reasons::REFUND_OVER_CREDIT], []], array_values(array_map($this->reasons(...), $page['actions'])));
        $this->assertSame([null, null, [], [], []], [$page['void'], $page['copied_from'], $page['copies'], $page['receipts'], $page['receipts_taken_off']]);
        $this->assertSame($before, $this->rowsWritten(), 'reading writes nothing');

        // A use taken off: it can be used again, and the credit's own place on its bill stays.
        app(CreditUses::class)->takeOff($use, '2027-05-09', 'The wrong bill', md5('off'));
        $page = $reading->on($credit, self::TODAY);
        $this->assertSame([[2500, 1500, 1000, 0, 1500], [true, false, false]], [self::amounts($page), array_column($page['settled'], 'stands')]);
        $this->assertSame([[], [], []], array_values(array_map($this->reasons(...), $page['actions'])));
        $this->assertSame([[2500, 1500, 2500, 0, 0], [true, true]], [self::amounts($reading->on($credit, '2027-05-08')), array_column($reading->on($credit, '2027-05-08')['settled'], 'stands')]);

        // Voided and copied.
        $made = app(BillVoids::class)->voidAndCopy($credit, self::TODAY, 'The wrong amount', md5('void'));
        $copy = $this->recordCredit($made->form, 'copy');
        $page = $reading->on($credit, self::TODAY);
        $this->assertSame([[2500, 1500, 0, 0, 0], 'The wrong amount', [$copy->id], $credit->id], [self::amounts($page), $page['void']['reason'], array_column($page['copies'], 'id'), $reading->on($copy, self::TODAY)['copied_from']->id]);
        $this->assertSame([Reasons::ALREADY_VOID], $this->reasons($page['actions']['void']));
    }

    public function test_a_carried_in_credit_has_no_entry_and_no_lines_and_is_never_void(): void
    {
        $credit = $this->carryInACredit();
        $bill = $this->billOf(500);
        $this->useOn($credit, $bill, 500, 'use', '2027-05-06');
        $refund = $this->refundCredit($this->creditRefundForm([[$credit, 700]], ['refund_date' => '2027-05-07']), 'refund');
        $page = app(VendorCreditReading::class)->on($credit, self::TODAY);

        $this->assertSame([true, null, [], null], [$page['document']->isCarriedIn(), $page['entry'], $page['lines'], $page['bill']]);
        $this->assertSame([2000, 2000, 500, 700, 800], self::amounts($page));
        $this->assertSame([['2027-05-06', 'Bill 1', 500, false, true]], self::settledOn($page));
        $this->assertSame([[$refund->id, 700]], array_map(static fn (array $row): array => [$row['document']->id, $row['amount']->minor()], $page['refunds']));
        $this->assertSame([[Reasons::APPLICATION_OVER_OPEN_BALANCE], [], [Reasons::CARRIED_IN_ITEM, Reasons::CREDIT_WAS_REFUNDED]], array_values(array_map($this->reasons(...), $page['actions'])));

        // Read on a day before the start date, nothing can be done yet.
        $page = app(VendorCreditReading::class)->on($credit, '2027-04-01');
        $this->assertSame(['2027-04-22', [2000, 2000, 0, 0, 2000]], [$page['on'], self::amounts($page)]);
        $this->assertSame([Reasons::BEFORE_PAYABLES_START, Reasons::BEFORE_PAYABLES_START], [$this->reasons($page['actions']['use_credit'])[0], $this->reasons($page['actions']['refund_credit'])[0]]);
    }

    public function test_a_credits_files_are_with_it_and_those_taken_off_apart(): void
    {
        $credit = $this->recordCredit($this->creditForm(['receipts' => [['name' => 'a.pdf', 'bytes' => $this->receiptPdf('a')], ['name' => 'b.pdf', 'bytes' => $this->receiptPdf('b')]]]), 'credit');
        [$kept, $off] = Receipt::query()->orderBy('id')->get()->all();
        app(Receipts::class)->remove($off, 'The wrong page', md5('off'));
        $page = app(VendorCreditReading::class)->on($credit, self::TODAY);
        $this->assertSame([[$kept->id], [$off->id]], [array_column($page['receipts'], 'id'), array_column($page['receipts_taken_off'], 'id')]);
    }

    public function test_a_refund_of_two_credits_and_its_void(): void
    {
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-05']), 'credit');
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'amount_minor' => 900, 'keep_credit' => true]), 'pay');
        $refund = $this->refundCredit($this->creditRefundForm([[$payment, 900], [$credit, 1200]], ['refund_date' => '2027-05-07', 'reference' => 'T-4']), 'refund');
        $reading = app(CreditRefundReading::class);
        $before = $this->rowsWritten();
        $page = $reading->on($refund->id, self::TODAY);

        $this->assertSame([$refund->id, self::TODAY, 'bank transfer T-4', $refund->entry_id, '1010', 2100], [$page['document']->id, $page['on'], $page['words'], $page['entry']->id, $page['document']->account->code, $page['document']->amount_minor]);
        $this->assertSame([['payment', $payment->id, 'Bill payment 1', '2027-05-06', 900], ['credit', $credit->id, 'Vendor credit 1', '2027-05-05', 1200]], array_map(static fn (array $row): array => [$row['from_type'], $row['from_id'], $row['label'], $row['date'], $row['amount']->minor()], $page['draws']));
        $this->assertSame([null, ['matches' => [], 'start' => null, 'returned' => null], []], [$page['void'], $page['bank'], $this->reasons($page['actions']['void'])]);
        $this->assertSame($before, $this->rowsWritten(), 'reading writes nothing');
        $this->assertSame('2027-05-07', $reading->on($refund, '2027-05-01')['on']);

        $void = $this->voidIt($refund, '2027-05-09', 'It never came');
        $page = $reading->on($refund, self::TODAY);
        $this->assertSame(['2027-05-09', 'It never came', $void->reversal_entry_id], [$page['void']['date'], $page['void']['reason'], $page['void']['entry']->id]);
        $this->assertSame([Reasons::ALREADY_VOID], $this->reasons($page['actions']['void']));
        $this->assertCount(2, $page['draws'], 'what it drew is still told');
        $this->assertInstanceOf(VendorCreditRefund::class, $page['document']);
    }
}
