<?php

namespace Tests\Feature\Bills;

use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Expenses\ReceiptFault;
use App\Expenses\Receipts;
use App\Expenses\ReceiptStore;
use App\Expenses\StoredReceipts;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\Receipt;
use App\Models\VendorBill;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * Files of a bill, carried in or not: kept by the receipts services as an
 * expense's are (App\Expenses\Receipts, whose own rules ReceiptsTest proves):
 * given with the form, added later, taken off, kept by a copy, and in the
 * receipts' part of anvil:documents:check.
 */
class BillReceiptsTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    private function attach(VendorBill $bill, string $name, string $words, string $key): Receipt
    {
        return app(Receipts::class)->attach($bill, $name, $this->receiptPdf($words), md5($key));
    }

    public function test_a_file_is_added_to_and_taken_off_either_kind_of_bill_and_nothing_posts(): void
    {
        foreach ([$this->recordBill($this->billForm(), 'form'), $this->carryInABill()] as $bill) {
            $what = $bill->label();
            $before = $this->rowsWritten();
            $receipt = $this->attach($bill, 'Keyline May.pdf', $what, $what);
            $this->assertSame(['vendor_bill', $bill->id, 'Keyline May.pdf'], [$receipt->document_type, $receipt->document_id, $receipt->name], $what);
            $this->assertSame(['stored receipts', 'receipts', 'activity_history'], array_keys(array_diff_assoc($this->rowsWritten(), $before)), $what);
            $this->assertFalse($this->attach($bill, 'again.pdf', $what, "{$what} again")->wasRecentlyCreated, 'the same file once');

            app(Receipts::class)->remove($receipt, 'Another bill\'s', md5("{$what} off"));
            $this->assertCount(0, Receipts::of($bill), $what);

            foreach ([Action::RECEIPT_ATTACHED, Action::RECEIPT_REMOVED] as $action) {
                $this->assertSame(1, HistoryEntry::query()->where('action', $action)->where('subject_type', 'vendor_bill')->where('subject_id', $bill->id)->count(), "{$what}: {$action}");
            }
        }

        $this->assertTheBooksCheck();
    }

    public function test_a_receipt_of_a_bill_is_not_an_expenses_with_the_same_id(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $this->assertSame($bill->id, $expense->id);
        $this->attach($bill, 'a.pdf', 'words', 'key');
        $this->assertSame([1, 0], [Receipts::of($bill)->count(), Receipts::of($expense)->count()]);
        $this->expectException(InvalidArgumentException::class);
        app(Receipts::class)->attach($expense, 'a.pdf', $this->receiptPdf('words'), md5('key'));
    }

    public function test_files_given_with_the_form_are_kept_with_it_and_one_refused_refuses_the_form(): void
    {
        $good = ['name' => 'a.pdf', 'bytes' => $this->receiptPdf('a')];
        $carriedIn = ['receipts' => [$good, ['name' => 'b.jpg', 'bytes' => $this->receiptPhoto()]]];
        $record = ['a bill' => fn (array $files): VendorBill => $this->recordBill($this->billForm($files), 'form'), 'a carried-in bill' => fn (array $files): VendorBill => $this->carryInABill($files)];

        foreach ($record as $what => $write) {
            $this->assertRefusedFor(['receipt_kind'], static fn () => $write(['receipts' => [$good, ['name' => 'b.pdf', 'bytes' => 'text']]]), $what);
            $bill = $write($carriedIn);
            $this->assertSame(['a.pdf', 'b.jpg'], Receipts::of($bill)->pluck('name')->all(), $what);
            $this->assertSame(1, HistoryEntry::query()->where('subject_type', 'vendor_bill')->where('subject_id', $bill->id)->distinct()->count('batch'), "{$what}: one batch");
            $before = $this->rowsWritten();
            $this->assertFalse($write($carriedIn)->wasRecentlyCreated);
            $this->assertSame($before, $this->rowsWritten(), $what);
        }
    }

    public function test_a_copy_keeps_the_voided_bills_files_it_is_asked_to(): void
    {
        $wrong = $this->recordBill($this->billForm(), 'wrong');
        [$kept, $left] = [$this->attach($wrong, 'a.pdf', 'a', 'a'), $this->attach($wrong, 'b.pdf', 'b', 'b')];
        $form = app(BillVoids::class)->voidAndCopy($wrong, null, 'The wrong account', md5('void'))->form;
        $this->assertArrayNotHasKey('receipts', $form);

        // Not one of another bill's, and not without a copy.
        $other = $this->attach($this->recordBill($this->billForm(), 'other'), 'c.pdf', 'c', 'c');
        $refused = $this->assertRefusedFor(['receipt_not_available'], fn () => $this->recordBill(['keep_receipts' => [$other->id]] + $form, 'copy'));
        $this->assertSame('A receipt chosen for the copy is not kept with Bill 1 any more.', $refused->refusals()[0]->sentence);
        $refused = $this->assertRefusedFor(['receipt_not_available'], fn () => $this->recordBill($this->billForm(['keep_receipts' => [$kept->id]]), 'no copy'));
        $this->assertSame('Only a copy of a voided document can keep its receipts.', $refused->refusals()[0]->sentence);

        $copy = app(Bills::class)->record(['keep_receipts' => [$kept->id]] + $form, md5('copy'));
        $this->assertSame(['a.pdf'], Receipts::of($copy)->pluck('name')->all());
        $this->assertSame([$kept->id, $left->id], Receipts::of($wrong)->modelKeys(), 'the voided bill keeps its own');
        $this->assertStringContainsString('PASS: 4 receipts checked', $this->assertTheBooksCheck());
    }

    public function test_the_check_names_a_bills_missing_file(): void
    {
        $receipt = $this->attach($this->carryInABill(), 'a.pdf', 'a', 'a');
        unlink(ReceiptStore::store()->path($receipt->sha256));
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("FAULT (receipt_missing): Receipt {$receipt->id}, a.pdf, of Bill 1: its stored file is missing from the receipts store.", $output);
        $this->expectException(ReceiptFault::class);
        app(StoredReceipts::class)->read($receipt);
    }
}
