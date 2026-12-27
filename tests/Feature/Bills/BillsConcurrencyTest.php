<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPaymentRuns;
use App\Bills\PayablesSettings;
use App\Bills\RunPayment;
use App\Contacts\Contacts;
use App\Expenses\Receipts;
use App\Ledger\Refused;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Closure;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * Bills, what is carried in, and voids at once, where the engine allows it
 * (MySQL and MariaDB; SQLite lets one writer in at a time, so every test here
 * is skipped on it), in the style of ExpensesConcurrencyTest: the first runs
 * inside an open transaction on the default connection; a second connection
 * tries at the same time and must wait (its lock wait is cut to one second);
 * once the first commits, the second goes ahead and sees what the first did.
 *
 * Covered: the same bill form, and the same carried-in form, sent twice at
 * once (one row, one entry); two bills to different vendors (the second waits
 * for the ledger, then takes the next id and number); two bills of one vendor
 * with one number (the second is told of the first); two voids of one bill,
 * the same and a different one; a copy behind the void it needs; a first bill
 * and a change of the start date, each first; a new bill while another
 * connection holds the last bill's row, as a void waiting for the ledger does,
 * which it must not wait for; and the same file added twice. Then what settles
 * bills: each form sent twice at once (a payment, a credit, a use, a take-off,
 * a refund, and the void of each document); two payments of one bill, and two
 * credits for one; one credit used twice, and used and paid back; a payment
 * and a void of its bill, each first; a use of a payment's rest behind the
 * payment's void; and a vendor retired behind a bill. And a payment run: the
 * same one sent twice at once, and two runs that tick one bill.
 */
class BillsConcurrencyTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsBills;
    use RunsOnEngines;

    private const SECOND = 'second_writer';

    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->startBillBooks();

        $default = DB::getDefaultConnection();
        config(['database.connections.'.self::SECOND => config("database.connections.{$default}")]);
        DB::purge(self::SECOND);
        DB::connection(self::SECOND)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::purge(self::SECOND);
        parent::tearDown();
    }

    private function asTheSecondWriter(Closure $do): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND);

        try {
            return $do();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    private function assertTheSecondWriterWaits(Closure $do, string $what): void
    {
        $waited = null;

        try {
            $this->asTheSecondWriter($do);
        } catch (PDOException $error) {
            $waited = $error;
        }

        $this->assertNotNull($waited, "{$what}: the second writer must wait for the first.");
        $this->assertStringContainsStringIgnoringCase('lock wait timeout', $waited->getMessage(), $what);
        $this->assertSame(0, DB::connection(self::SECOND)->transactionLevel(), "{$what}: the second writer's transaction was rolled back");
    }

    /** @param Closure(): mixed $do */
    private function assertTheSecondWriterIsRefused(string $reason, Closure $do, string $what): void
    {
        try {
            $this->asTheSecondWriter($do);
        } catch (Refused $refused) {
            $this->assertSame([$reason], $refused->reasons(), $what);

            return;
        }

        $this->fail("{$what}: it sees what the first did and is refused");
    }

    public function test_the_same_form_sent_twice_at_once_gives_one(): void
    {
        $this->books();
        $form = $this->billForm();
        $entries = LedgerEntry::query()->count();
        $writes = [
            'a bill' => fn (): VendorBill => $this->recordBill($form, 'form'),
            'a carried-in bill' => fn (): VendorBill => $this->carryInABill(),
            'a carried-in credit' => fn (): VendorCredit => $this->carryInACredit(),
        ];

        foreach ($writes as $what => $write) {
            DB::beginTransaction();
            $first = $write();
            $this->assertTheSecondWriterWaits($write, $what);
            DB::commit();

            $again = $this->asTheSecondWriter($write);
            $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], $what);
        }

        $this->assertSame([2, 1, $entries + 1], [VendorBill::query()->count(), VendorCredit::query()->count(), LedgerEntry::query()->count()]);
    }

    public function test_the_form_of_what_settles_a_bill_sent_twice_at_once_gives_one(): void
    {
        $this->books();
        [$bill, $other] = [$this->recordBill($this->billForm(), 'bill'), $this->recordBill($this->billForm(), 'other')];
        $held = $this->recordCredit($this->creditForm(), 'held');
        $payment = $this->billPaymentForm(['amount_minor' => 4000], [[$bill, 1000], [$other, 3000]]);
        $credit = $this->creditForm(['vendor_bill_id' => $bill->id]);
        $refund = $this->creditRefundForm([[$held, 500]]);
        $writes = [
            'a payment' => fn (): BillPayment => $this->payBills($payment, 'pay'),
            'a credit' => fn (): VendorCredit => $this->recordCredit($credit, 'credit'),
            'a use' => fn (): BillApplication => $this->useOn($held, $other, 700, 'use'),
            'a refund' => fn (): VendorCreditRefund => $this->refundCredit($refund, 'refund'),
            'a take-off' => fn (): BillApplication => $this->takeOff(BillApplication::query()->where('request_key', md5('use'))->sole(), key: 'off'),
            'a refund\'s void' => fn (): DocumentVoid => $this->voidIt(VendorCreditRefund::query()->sole()),
            'a payment\'s void' => fn (): DocumentVoid => $this->voidIt(BillPayment::query()->sole()),
            'a credit\'s void' => fn (): DocumentVoid => $this->voidIt(VendorCredit::query()->orderByDesc('id')->firstOrFail()),
        ];

        foreach ($writes as $what => $write) {
            DB::beginTransaction();
            $first = $write();
            $this->assertTheSecondWriterWaits($write, $what);
            DB::commit();

            $again = $this->asTheSecondWriter($write);
            $this->assertSame([$first->getKey(), false], [$again->getKey(), $again->wasRecentlyCreated], $what);
        }

        $this->assertSame([5000, 5000, 2000], [$this->owed($bill), $this->owed($other), $this->left($held)], 'all of it undone again');
        $this->assertTheBooksCheck();
    }

    /**
     * The first commits while the second waits; then the second is refused by what the first did.
     *
     * @param  Closure(): mixed  $first
     * @param  Closure(): mixed  $second
     */
    private function assertTheSecondIsRefusedByTheFirst(Closure $first, Closure $second, string $reason, string $what): void
    {
        DB::beginTransaction();
        $first();
        $this->assertTheSecondWriterWaits($second, $what);
        DB::commit();
        $this->assertTheSecondWriterIsRefused($reason, $second, $what);
        $this->assertTheBooksCheck($what);
    }

    public function test_a_bill_is_not_paid_or_credited_twice_over(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $pay = fn (string $key): Closure => fn (): BillPayment => $this->payBills($this->billPaymentForm(['amount_minor' => 3000], [[$bill, 3000]]), $key);
        $this->assertTheSecondIsRefusedByTheFirst($pay('one'), $pay('two'), 'application_over_open_balance', 'two payments of one bill');

        $credit = fn (string $key): Closure => fn (): VendorCredit => $this->recordCredit($this->creditForm(['vendor_bill_id' => $bill->id, 'total_minor' => 3000]), $key);
        $this->assertTheSecondIsRefusedByTheFirst($credit('credit one'), $credit('credit two'), 'credit_over_bill', 'two credits for one bill');
        $this->assertSame([1, 1, 0], [BillPayment::query()->count(), VendorCredit::query()->count(), $this->owed($bill)]);
    }

    /** @param list<RunPayment> $done @return list<array{0: int|null, 1: bool|null, 2: list<string>|null}> what a run did for each vendor: the payment, whether it is new, or why not */
    private static function outcome(array $done): array
    {
        return array_map(static fn (RunPayment $of): array => [$of->payment?->id, $of->payment?->wasRecentlyCreated, $of->refused?->reasons()], $done);
    }

    public function test_a_payment_run_beside_itself_and_beside_another_pays_each_bill_once(): void
    {
        $this->books();
        $corliss = $this->vendor('Corliss Fuel and Auto');
        [$one, $two] = [$this->recordBill($this->billForm(['contact_id' => $corliss->id]), 'one'), $this->recordBill($this->billForm(), 'two')];
        $form = [
            'payment_date' => '2027-05-10', 'account_id' => $this->accountId('1010'), 'method' => 'check',
            'bills' => array_map(static fn (VendorBill $bill): array => ['vendor_bill_id' => $bill->id, 'owed_minor' => 5000], [$one, $two]),
        ];
        $run = static fn (string $key): Closure => static fn (): array => app(BillPaymentRuns::class)->record($form, md5($key));

        // The first is in the middle of its run: Corliss's payment is written and not committed.
        DB::beginTransaction();
        $first = app(BillPaymentRuns::class)->record(['bills' => [$form['bills'][0]]] + $form, md5('run'));
        $this->assertTheSecondWriterWaits($run('run'), 'the same run at its first vendor');
        $this->assertTheSecondWriterWaits($run('another'), 'another run of the same bill');
        DB::commit();

        // The same run: the first vendor's is the answer, and the other's is recorded. Another run: each is refused.
        $id = $first[0]->payment?->id;
        $this->assertSame([[$id, false, null], [$id + 1, true, null]], self::outcome($this->asTheSecondWriter($run('run'))));
        $this->assertSame([[null, null, ['application_over_open_balance']], [null, null, ['application_over_open_balance']]], self::outcome($this->asTheSecondWriter($run('another'))));
        $this->assertSame([2, 0, 0], [BillPayment::query()->count(), $this->owed($one), $this->owed($two)]);
        $this->assertTheBooksCheck();
    }

    public function test_a_credit_is_not_used_twice_over(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $use = fn (string $key): Closure => fn (): BillApplication => $this->useOn($credit, $bill, 1500, $key);
        $this->assertTheSecondIsRefusedByTheFirst($use('one'), $use('two'), 'application_over_credit', 'two uses of one credit');
        $refund = fn (): VendorCreditRefund => $this->refundCredit($this->creditRefundForm([[$credit, 500]]), 'refund');
        $this->assertTheSecondIsRefusedByTheFirst($refund, fn (): BillApplication => $this->useOn($credit, $bill, 500, 'three'), 'application_over_credit', 'a use behind a refund');
        $this->assertTheSecondIsRefusedByTheFirst(fn () => $this->voidIt(VendorCreditRefund::query()->sole()), fn () => $this->refundCredit($this->creditRefundForm([[$credit, 501]]), 'more'), 'refund_over_credit', 'a refund behind a refund\'s void');
        $this->assertSame(500, $this->left($credit));
    }

    public function test_a_payment_and_a_void_of_what_it_names_happen_one_after_the_other(): void
    {
        $this->books();
        [$paid, $void] = [$this->recordBill($this->billForm(), 'paid'), $this->recordBill($this->billForm(), 'void')];
        $pay = fn (VendorBill $bill): BillPayment => $this->payBills($this->billPaymentForm(['amount_minor' => 6000, 'keep_credit' => true], [[$bill, 5000]]), "pay {$bill->id}");
        $this->assertTheSecondIsRefusedByTheFirst(fn () => $pay($paid), fn () => $this->voidIt($paid), 'bill_has_applications', 'a void behind a payment of the bill');
        $this->assertTheSecondIsRefusedByTheFirst(fn () => $this->voidIt($void), fn () => $pay($void), 'bill_void', 'a payment behind the bill\'s void');

        $payment = BillPayment::query()->sole();
        $bill = $this->recordBill($this->billForm(), 'another');
        $this->assertTheSecondIsRefusedByTheFirst(fn () => $this->voidIt($payment), fn () => $this->useOn($payment, $bill, 1000, 'use'), 'application_over_credit', 'a use behind the payment\'s void');
        $this->assertSame([5000, 5000], [$this->owed($paid), $this->owed($bill)]);
    }

    public function test_a_vendor_is_not_retired_behind_a_bill(): void
    {
        $this->books();
        $vendor = $this->vendor()->id;
        $this->assertTheSecondIsRefusedByTheFirst(fn () => $this->recordBill($this->billForm(), 'bill'), static fn () => app(Contacts::class)->retire($vendor), 'vendor_has_balance', 'retiring behind a bill');
    }

    public function test_two_bills_at_once_happen_one_after_the_other(): void
    {
        $this->books();
        $one = $this->billForm();
        $other = $this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]);

        DB::beginTransaction();
        $first = $this->recordBill($one, 'first');
        $this->assertTheSecondWriterWaits(fn () => $this->recordBill($other, 'second'), 'another vendor\'s bill');
        DB::commit();

        $second = $this->asTheSecondWriter(fn () => $this->recordBill($other, 'second'));
        $this->assertSame($first->id + 1, $second->id);
        $this->assertSame((int) substr((string) $first->entry?->number, 2) + 1, (int) substr((string) $second->entry?->number, 2), 'the numbers have no gap');
        $this->assertTheBooksCheck();
    }

    public function test_two_bills_with_one_number_at_once_are_not_both_recorded_unasked(): void
    {
        $this->books();
        $form = $this->billForm(['number' => 'K-2041']);

        DB::beginTransaction();
        $this->recordBill($form, 'first');
        $this->assertTheSecondWriterWaits(fn () => $this->recordBill($form, 'second'), 'the same number');
        DB::commit();
        $this->assertTheSecondWriterIsRefused('duplicate_bill_number', fn () => $this->recordBill($form, 'second'), 'the same number');
        $this->assertSame(1, VendorBill::query()->count());
    }

    public function test_two_voids_of_one_bill_at_once_give_one(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $entries = LedgerEntry::query()->count();

        DB::beginTransaction();
        $first = $this->voidBill($bill, key: 'form');
        $this->assertTheSecondWriterWaits(fn () => $this->voidBill($bill, key: 'form'), 'the same void');
        DB::commit();

        foreach (['form', 'new form'] as $key) {
            $again = $this->asTheSecondWriter(fn () => $this->voidBill($bill, key: $key));
            $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], $key);
        }

        $this->assertTheSecondWriterIsRefused('already_void', fn () => $this->voidBill($bill, reason: 'Another reason', key: 'other'), 'another void');
        $this->assertSame([$entries + 1, 1], [LedgerEntry::query()->count(), DocumentVoid::query()->where('document_type', 'vendor_bill')->count()]);
    }

    public function test_a_copy_sees_the_void_it_waited_for(): void
    {
        $this->books();
        $wrong = $this->recordBill($this->billForm(['number' => 'K-1']), 'wrong');
        $copy = $this->billForm(['number' => 'K-1', 'copied_from_vendor_bill_id' => $wrong->id]);

        DB::beginTransaction();
        $this->voidBill($wrong);
        $this->assertTheSecondWriterWaits(fn () => $this->recordBill($copy, 'copy'), 'a copy behind the void');
        DB::commit();
        $this->assertTrue($this->asTheSecondWriter(fn () => $this->recordBill($copy, 'copy'))->wasRecentlyCreated);
    }

    public function test_a_first_bill_and_a_change_of_the_start_date_happen_one_after_the_other(): void
    {
        $this->books();
        $form = $this->billForm();
        $change = static fn (?string $date) => app(PayablesSettings::class)->setStartDate($date);

        // The date is taken away first: the bill then finds none.
        DB::beginTransaction();
        $change(null);
        $this->assertTheSecondWriterWaits(fn () => $this->recordBill($form, 'form'), 'a bill behind the start date');
        DB::commit();
        $this->assertTheSecondWriterIsRefused('no_payables_start_date', fn () => $this->recordBill($form, 'form'), 'a bill with no start date');

        // The bill first: the date is then fixed.
        $change('2027-05-01');
        DB::beginTransaction();
        $this->recordBill($form, 'form');
        $this->assertTheSecondWriterWaits(static fn () => $change(null), 'the start date behind a bill');
        DB::commit();
        $this->assertTheSecondWriterIsRefused('start_date_fixed', static fn () => $change(null), 'the start date');
    }

    public function test_a_new_bill_does_not_wait_for_a_void_that_holds_the_last_one(): void
    {
        $this->books();
        $last = $this->recordBill($this->billForm(), 'last');
        $form = $this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]);

        // What a void holds while it waits for the ledger: were the new bill to want it too, neither could go on.
        DB::beginTransaction();
        VendorBill::query()->whereKey($last->id)->lockForUpdate()->firstOrFail();
        $this->assertSame($last->id + 1, $this->asTheSecondWriter(fn () => $this->recordBill($form, 'new'))->id);
        DB::rollBack();
    }

    public function test_the_same_file_added_twice_at_once_gives_one_receipt(): void
    {
        $this->books();
        $bill = $this->recordBill($this->billForm(), 'bill');
        $attach = fn (string $key): Receipt => app(Receipts::class)->attach($bill, 'a.pdf', $this->receiptPdf(), md5($key));

        DB::beginTransaction();
        $first = $attach('form');
        $this->assertTheSecondWriterWaits(static fn () => $attach('other form'), 'the same file');
        DB::commit();
        $again = $this->asTheSecondWriter(static fn () => $attach('other form'));
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
    }
}
