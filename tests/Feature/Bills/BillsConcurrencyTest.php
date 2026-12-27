<?php

namespace Tests\Feature\Bills;

use App\Bills\PayablesSettings;
use App\Expenses\Receipts;
use App\Ledger\Refused;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\VendorBill;
use App\Models\VendorCredit;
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
 * which it must not wait for; and the same file added twice.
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
