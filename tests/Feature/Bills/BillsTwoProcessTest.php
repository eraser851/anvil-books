<?php

namespace Tests\Feature\Bills;

use App\Ledger\Numbering;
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
 * beside a void of the bill it made.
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
