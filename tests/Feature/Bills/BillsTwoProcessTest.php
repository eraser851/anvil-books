<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPaymentRuns;
use App\Ledger\Numbering;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * A bill, a carried-in bill and a void from a second process (see
 * Tests\Support\StartsASecondWriter), on MySQL and MariaDB: each waits for the
 * first's open transaction and goes on when it commits, where
 * BillsConcurrencyTest's second connection can only give up.
 *
 * Covered: a bill behind another vendor's (it holds its vendor, then waits for
 * the ledger, whose row the first has changed by the time it gets it); the
 * same bill form behind itself, and the same carried-in form behind itself
 * (each answers with the first); a bill with the number of one it waited for
 * (refused); the same void behind itself; then two that could each wait for
 * the other: a bill beside a void of the last one, and a form sent again
 * beside a void of the bill it made. Then the same of what settles bills: a
 * payment behind another vendor's; the form of a payment, a credit, a use, a
 * take-off and a refund behind itself; a second payment of one bill, a void of
 * a bill behind its payment, and a use behind a refund of the same credit
 * (each refused by what it waited for); and a payment beside a void of the
 * last one, and its form sent again beside the void of what it made. And a
 * payment run: behind itself, behind a payment of one of its bills (that
 * vendor is refused and the other is paid), and beside another whose vendors
 * are the same, neither of which ever waits for the other's.
 */
class BillsTwoProcessTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;
    use StartsASecondWriter;

    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->startBillBooks();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /** @param array<string, mixed> $form @return array<string, mixed> */
    private function billOrder(array $form, string $key): array
    {
        return ['do' => 'record_bill', 'fields' => $form, 'key' => md5($key)];
    }

    /** @return array<string, mixed> */
    private function voidOrder(VendorBill $bill, string $key): array
    {
        return ['do' => 'void_bill', 'bill' => $bill->id, 'date' => '2027-05-10', 'reason' => 'Entered twice', 'key' => md5($key)];
    }

    public function test_a_bill_goes_through_after_another_vendors(): void
    {
        $this->books();
        $order = $this->billOrder($this->billForm(), 'second');
        $form = $this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]);
        $entries = LedgerEntry::query()->count();

        DB::beginTransaction();
        $first = $this->recordBill($form, 'first');
        $bill = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), 'a bill behind another vendor\'s');
        $this->assertSame([true, 'bill', $first->id + 1], [$bill['created'], $bill['kind'], $bill['id']]);
        $this->assertSame($entries + 2, LedgerEntry::query()->count());
        $this->assertTheBooksCheck();
    }

    public function test_the_same_form_answers_with_the_first(): void
    {
        $this->books();
        $form = $this->billForm();
        $carriedIn = ['contact_id' => $this->vendor()->id, 'number' => 'K-1', 'bill_date' => '2027-04-20', 'due_date' => null, 'total_minor' => 8000, 'memo' => null];
        $pairs = [
            'a bill' => [$this->billOrder($form, 'form'), fn (): VendorBill => $this->recordBill($form, 'form')],
            'a carried-in bill' => [['do' => 'carry_in_bill', 'fields' => $carriedIn, 'key' => md5('carried in')], fn (): VendorBill => $this->carryInABill()],
        ];

        foreach ($pairs as $what => [$order, $write]) {
            DB::beginTransaction();
            $first = $write();
            $again = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), "{$what} behind itself");
            $this->assertSame([$first->id, false], [$again['id'], $again['created']], $what);
        }

        $this->assertSame(2, VendorBill::query()->count());
    }

    public function test_a_bill_sees_the_same_number_it_waited_for(): void
    {
        $this->books();
        $form = $this->billForm(['number' => 'K-2041']);
        DB::beginTransaction();
        $this->recordBill($form, 'first');
        $this->assertTheSecondWriterWasRefused(['duplicate_bill_number'], $this->answerAfterCommitting($this->billOrder($form, 'second')), 'the same number');
        $this->assertSame(1, VendorBill::query()->count());
    }

    public function test_the_same_void_answers_with_the_first(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $entries = LedgerEntry::query()->count();

        DB::beginTransaction();
        $first = $this->voidBill($bill, key: 'first');
        $void = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->voidOrder($bill, 'second')), 'the same void behind itself');
        $this->assertSame([$first->id, false], [$void['id'], $void['created']]);
        $this->assertSame([$entries + 1, 1], [LedgerEntry::query()->count(), DocumentVoid::query()->where('document_type', 'vendor_bill')->count()]);
    }

    public function test_a_bill_and_a_void_of_the_last_one_both_go_through(): void
    {
        $this->books();
        $last = $this->recordBill($this->billForm(), 'last');
        $form = $this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]);

        // The void locks the last bill and waits for the ledger; then the first chooses the next id (DocumentIds::next()).
        DB::beginTransaction();
        app(Numbering::class)->holdLedger();
        [$next, $answer] = $this->answerAfterWriting($this->voidOrder($last, 'second'), fn () => $this->recordBill($form, 'first'), 'a bill and a void of the last one');

        $this->assertSame($last->id + 1, $next->id);
        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, 'a void of the last bill')['created']);
        $this->assertTheBooksCheck();
    }

    /** @param array<string, mixed> $form @return array<string, mixed> */
    private static function order(string $do, array $form, string $key): array
    {
        return ['do' => $do, 'fields' => $form, 'key' => md5($key)];
    }

    /** @return array<string, mixed> */
    private static function voidOf(string $do, int $id, string $key): array
    {
        return ['do' => $do, 'document' => $id, 'date' => '2027-05-10', 'reason' => 'Entered twice', 'key' => md5($key)];
    }

    public function test_a_payment_goes_through_after_another_vendors(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $order = self::order('record_bill_payment', $this->billPaymentForm([], [[$bill, 5000]]), 'second');
        $form = $this->billPaymentForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id, 'keep_credit' => true]);

        DB::beginTransaction();
        $first = $this->payBills($form, 'first');
        $payment = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), 'a payment behind another vendor\'s');
        $this->assertSame([true, $first->id + 1, 0], [$payment['created'], $payment['id'], $this->owed($bill)]);
        $this->assertTheBooksCheck();
    }

    public function test_the_forms_of_what_settles_a_bill_answer_with_the_first(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $held = $this->recordCredit($this->creditForm(), 'held');
        $pay = $this->billPaymentForm(['amount_minor' => 1000], [[$bill, 1000]]);
        $credit = $this->creditForm(['vendor_bill_id' => $bill->id, 'total_minor' => 1000]);
        $use = $this->useForm([[$held, $bill, 500]]);
        $refund = $this->creditRefundForm([[$held, 500]]);
        $pairs = [
            'a payment' => [self::order('record_bill_payment', $pay, 'pay'), fn () => $this->payBills($pay, 'pay')],
            'a credit' => [self::order('record_vendor_credit', $credit, 'credit'), fn () => $this->recordCredit($credit, 'credit')],
            'a use' => [self::order('use_vendor_credit', $use, 'use'), fn () => $this->useOn($held, $bill, 500, 'use')],
            'a refund' => [self::order('refund_vendor_credit', $refund, 'refund'), fn () => $this->refundCredit($refund, 'refund')],
        ];

        foreach ($pairs as $what => [$order, $write]) {
            DB::beginTransaction();
            $first = $write();
            $again = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), "{$what} behind itself");
            $this->assertSame([$first->id, false], [$again['id'], $again['created']], $what);
        }

        $application = BillApplication::query()->where('request_key', md5('use'))->sole();
        DB::beginTransaction();
        $first = $this->takeOff($application, key: 'off');
        $again = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'take_off_bill', 'application' => $application->id, 'date' => '2027-05-10', 'reason' => 'The wrong bill', 'key' => md5('second')]), 'a take-off behind itself');
        $this->assertSame([$first->id, false], [$again['id'], $again['created']]);
        $this->assertTheBooksCheck();
    }

    public function test_what_waited_is_refused_by_what_the_first_did(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $pay = $this->billPaymentForm(['amount_minor' => 3000], [[$bill, 3000]]);
        DB::beginTransaction();
        $this->payBills($pay, 'first');
        $this->assertTheSecondWriterWasRefused(['application_over_open_balance'], $this->answerAfterCommitting(self::order('record_bill_payment', $pay, 'second')), 'a second payment of one bill');

        DB::beginTransaction();
        $this->refundCredit($this->creditRefundForm([[$credit, 1500]]), 'refund');
        $this->assertTheSecondWriterWasRefused(['application_over_credit'], $this->answerAfterCommitting(self::order('use_vendor_credit', $this->useForm([[$credit, $bill, 501]]), 'use')), 'a use behind a refund');

        $other = $this->recordBill($this->billForm(), 'other');
        DB::beginTransaction();
        $this->payBills($this->billPaymentForm([], [[$other, 5000]]), 'whole');
        $this->assertTheSecondWriterWasRefused(['bill_has_applications'], $this->answerAfterCommitting($this->voidOrder($other, 'void')), 'a void behind a payment');
        $this->assertTheBooksCheck();
    }

    /** A run's order over these bills of $50.00. @param list<VendorBill> $bills @return array<string, mixed> */
    private function runOrder(array $bills, string $key): array
    {
        return self::order('pay_run', [
            'payment_date' => '2027-05-10', 'account_id' => $this->accountId('1010'), 'method' => 'check',
            'bills' => array_map(static fn (VendorBill $bill): array => ['vendor_bill_id' => $bill->id, 'owed_minor' => 5000], $bills),
        ], $key);
    }

    public function test_a_payment_run_behind_itself_and_behind_a_payment(): void
    {
        $this->books();
        $corliss = $this->vendor('Corliss Fuel and Auto')->id;
        $bill = fn (int $vendor, string $key): VendorBill => $this->recordBill($this->billForm(['contact_id' => $vendor]), $key);
        $bills = [$bill($corliss, 'one'), $bill($this->vendor()->id, 'two')];
        $order = $this->runOrder($bills, 'run');

        // The whole run in the first's transaction, as no page would do it: the second waits for the first vendor and then finds both.
        DB::beginTransaction();
        $first = app(BillPaymentRuns::class)->record($order['fields'], md5('run'));
        $again = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), 'a run behind itself');
        $this->assertSame([[$first[0]->payment?->id, false], [$first[1]->payment?->id, false]], array_map(static fn (array $of): array => [$of['id'], $of['created']], $again));

        $bills = [$bill($corliss, 'three'), $bill($this->vendor()->id, 'four')];
        DB::beginTransaction();
        $this->payBills($this->billPaymentForm(['contact_id' => $corliss, 'amount_minor' => 1000], [[$bills[0], 1000]]), 'part');
        $done = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->runOrder($bills, 'another')), 'a run behind a payment of one of its bills');
        $this->assertSame([['application_over_open_balance'], null], array_column($done, 'refused'));
        $this->assertSame([4000, 0], [$this->owed($bills[0]), $this->owed($bills[1])]);
        $this->assertTheBooksCheck();
    }

    public function test_two_runs_at_once_never_end_each_other(): void
    {
        $this->books();
        $corliss = $this->vendor('Corliss Fuel and Auto')->id;
        $bills = [$this->recordBill($this->billForm(['contact_id' => $corliss]), 'one'), $this->recordBill($this->billForm(), 'two')];
        $order = $this->runOrder($bills, 'second');

        // The second starts as the first holds the ledger for its first vendor; from there the two go vendor by vendor, each waiting where it must.
        [$done, $answer] = $this->answerAtTheLedger($order, static fn (): array => app(BillPaymentRuns::class)->record($order['fields'], md5('first')), 'two runs of the same bills');
        $this->assertTrue($answer['ok'], (string) json_encode($answer));
        $this->assertSame(2, BillPayment::query()->count(), 'each bill is paid once, by one run or the other');
        $this->assertSame([0, 0], array_map(fn (VendorBill $bill): int => $this->owed($bill), $bills));

        foreach ($done as $index => $of) {
            $this->assertSame([$of->payment === null], [$answer['result'][$index]['refused'] === null], 'what one paid, the other was refused');
        }

        $this->assertTheBooksCheck();
    }

    public function test_a_payment_and_a_void_of_the_last_one_both_go_through(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $last = $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'last');
        $form = $this->billPaymentForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id, 'keep_credit' => true]);

        // The void locks the last payment and waits for the ledger; then the first chooses the next id (DocumentIds::next()).
        DB::beginTransaction();
        app(Numbering::class)->holdLedger();
        [$next, $answer] = $this->answerAfterWriting(self::voidOf('void_bill_payment', $last->id, 'second'), fn () => $this->payBills($form, 'first'), 'a payment and a void of the last one');

        $this->assertSame($last->id + 1, $next->id);
        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, 'a void of the last payment')['created']);
        $this->assertSame(5000, $this->owed($bill));
        $this->assertTheBooksCheck();
    }

    public function test_a_payments_form_sent_again_and_a_void_of_it_both_go_through(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $form = $this->billPaymentForm([], [[$bill, 5000]]);
        $payment = $this->payBills($form, 'form');

        [$again, $answer] = $this->answerAtTheLedger(self::voidOf('void_bill_payment', $payment->id, 'second'), fn () => $this->payBills($form, 'form'), 'a payment\'s form sent again');
        $this->assertSame([$payment->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, 'a void of the payment')['created']);
        $this->assertSame([1, 5000], [BillPayment::query()->count(), $this->owed($bill)]);
        $this->assertTheBooksCheck();
    }

    public function test_a_form_sent_again_and_a_void_of_the_bill_it_made_both_go_through(): void
    {
        $this->books();
        $form = $this->billForm();
        $bill = $this->recordBill($form, 'form');

        [$again, $answer] = $this->answerAtTheLedger($this->voidOrder($bill, 'second'), fn () => $this->recordBill($form, 'form'), 'a bill form sent again');
        $this->assertSame([$bill->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, 'a void of the bill')['created']);
        $this->assertTheBooksCheck();
    }
}
