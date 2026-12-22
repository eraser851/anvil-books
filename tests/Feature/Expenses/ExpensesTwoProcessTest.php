<?php

namespace Tests\Feature\Expenses;

use App\Expenses\Receipts;
use App\Expenses\VendorRefunds;
use App\Ledger\Numbering;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsExpenses;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * A refund, a void and a transfer from a second process (see Tests\Support\StartsASecondWriter),
 * on MySQL and MariaDB: each waits for the first's open transaction and goes on
 * when it commits, where ExpensesConcurrencyTest's second connection can only
 * give up.
 *
 * Covered: a refund behind another vendor's expense being recorded (the refund
 * holds its vendor and the expense it names, then waits for the ledger, whose
 * row the first has changed by the time it gets it); and a refund behind
 * another refund of the same expense (it waits on the vendor's row, then sees
 * the first and is refused); a void behind a refund of its expense (refused,
 * once it sees the refund), and behind the same void (it answers with the
 * first); a transfer behind an expense being recorded, with only the ledger to
 * wait for; and the same file added behind itself (it answers with the first).
 * Then two that could each wait for the other: an expense, and a transfer,
 * beside a void of the last one; and a form sent again beside a void of what
 * it made.
 * The file's bytes are made in MakesReceiptFiles and handed over as a file.
 */
class ExpensesTwoProcessTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsExpenses;
    use RunsOnEngines;
    use StartsASecondWriter;

    private Expense $expense;

    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->startExpenseBooks();
        $this->expense = $this->recordExpense($this->expenseForm(), 'charge');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function refundOrder(int $amount): array
    {
        return ['do' => 'vendor_refund', 'fields' => $this->expenseForm(['amount_minor' => $amount, 'refunds_expense_id' => $this->expense->id]), 'key' => md5('second')];
    }

    public function test_a_refund_from_a_second_process_goes_through_after_another_vendors_expense(): void
    {
        $this->books();
        $order = $this->refundOrder(5000);
        $form = $this->expenseForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id], [['6030', 5000]]);
        $entries = LedgerEntry::query()->count();

        DB::beginTransaction();
        $first = $this->recordExpense($form, 'first');
        $answer = $this->answerAfterCommitting($order);

        $refund = $this->assertTheSecondWriterWentThrough($answer, 'a refund behind an expense being recorded');
        $this->assertSame([true, Expense::KIND_VENDOR_REFUND, $first->id + 1], [$refund['created'], $refund['kind'], $refund['id']]);
        $this->assertSame($entries + 2, LedgerEntry::query()->count());
        $this->assertSame(0, app(VendorRefunds::class)->leftToRefund($this->expense));

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_refund_from_a_second_process_sees_the_refund_it_waited_for(): void
    {
        $this->books();
        $order = $this->refundOrder(3000);
        $form = $this->expenseForm(['amount_minor' => 3000, 'refunds_expense_id' => $this->expense->id]);

        DB::beginTransaction();
        $this->recordRefund($form, 'first');
        $answer = $this->answerAfterCommitting($order);

        $this->assertTheSecondWriterWasRefused(['refund_over_expense'], $answer, 'a second refund of the same expense');
        $this->assertSame(1, Expense::query()->where('kind', Expense::KIND_VENDOR_REFUND)->count());
        $this->assertSame(2000, app(VendorRefunds::class)->leftToRefund($this->expense));
    }

    /** @return array<string, mixed> */
    private function voidOrder(string $key): array
    {
        return ['do' => 'void_expense', 'expense' => $this->expense->id, 'date' => '2027-05-10', 'reason' => 'Entered twice', 'key' => md5($key)];
    }

    public function test_a_void_from_a_second_process_sees_the_refund_it_waited_for(): void
    {
        $this->books();
        $order = $this->voidOrder('second');
        $form = $this->expenseForm(['amount_minor' => 3000, 'refunds_expense_id' => $this->expense->id]);
        $voids = DocumentVoid::query()->count();

        DB::beginTransaction();
        $this->recordRefund($form, 'first');
        $answer = $this->answerAfterCommitting($order);

        $this->assertTheSecondWriterWasRefused(['refund_names_expense'], $answer, 'a void behind a refund being recorded');
        $this->assertSame($voids, DocumentVoid::query()->count());
    }

    public function test_the_same_void_from_a_second_process_answers_with_the_first(): void
    {
        $this->books();
        $entries = LedgerEntry::query()->count();

        DB::beginTransaction();
        $first = $this->voidOf($this->expense, key: 'first');
        $answer = $this->answerAfterCommitting($this->voidOrder('second'));

        $void = $this->assertTheSecondWriterWentThrough($answer, 'the same void behind itself');
        $this->assertSame([$first->id, false], [$void['id'], $void['created']]);
        $this->assertSame($entries + 1, LedgerEntry::query()->count());
    }

    public function test_a_transfer_from_a_second_process_goes_through_after_an_expense(): void
    {
        $this->books();
        $order = ['do' => 'transfer', 'fields' => $this->transferForm(), 'key' => md5('second')];
        $form = $this->expenseForm();
        $entries = LedgerEntry::query()->count();

        DB::beginTransaction();
        $this->recordExpense($form, 'first');
        $answer = $this->answerAfterCommitting($order);

        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, 'a transfer behind an expense being recorded')['created']);
        $this->assertSame($entries + 2, LedgerEntry::query()->count());

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_the_same_file_from_a_second_process_answers_with_the_first_receipt(): void
    {
        $this->books();
        $file = $this->dataDirectory().DIRECTORY_SEPARATOR.'to-attach';
        file_put_contents($file, $this->receiptPdf());

        DB::beginTransaction();
        $first = app(Receipts::class)->attach($this->expense, 'a.pdf', $this->receiptPdf(), md5('first'));
        $answer = $this->answerAfterCommitting(['do' => 'attach_receipt', 'expense' => $this->expense->id, 'name' => 'b.pdf', 'file' => $file, 'key' => md5('second')]);

        $receipt = $this->assertTheSecondWriterWentThrough($answer, 'the same file behind itself');
        $this->assertSame([$first->id, false], [$receipt['id'], $receipt['created']]);
        $this->assertCount(1, Receipts::of($this->expense));
    }

    /** @return array<string, mixed> */
    private function transferVoid(Transfer $transfer): array
    {
        return ['do' => 'void_transfer', 'transfer' => $transfer->id, 'date' => '2027-05-10', 'reason' => 'Entered twice', 'key' => md5('second')];
    }

    /** @param array<string, mixed> $answer */
    private function assertTheVoidWentThrough(array $answer, string $what): void
    {
        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, $what)['created']);
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_an_expense_and_a_void_of_the_last_expense_both_go_through(): void
    {
        $this->books();
        $form = $this->expenseForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id], [['6030', 5000]]);
        $this->assertSame($this->expense->id, (int) Expense::query()->max('id'), 'the expense being voided is the last');

        // The void locks the last expense and waits for the ledger; then the first chooses the next id (ExpenseWriter::nextId()).
        DB::beginTransaction();
        app(Numbering::class)->holdLedger();
        [$next, $answer] = $this->answerAfterWriting($this->voidOrder('second'), fn () => $this->recordExpense($form, 'first'), 'an expense and a void of the last one');

        $this->assertSame($this->expense->id + 1, $next->id);
        $this->assertTheVoidWentThrough($answer, 'a void of the last expense');
    }

    public function test_a_transfer_and_a_void_of_the_last_transfer_both_go_through(): void
    {
        $this->books();
        $last = $this->recordTransfer($this->transferForm(), 'last');
        $form = $this->transferForm();

        DB::beginTransaction();
        app(Numbering::class)->holdLedger();
        [$next, $answer] = $this->answerAfterWriting($this->transferVoid($last), fn () => $this->recordTransfer($form, 'first'), 'a transfer and a void of the last one');

        $this->assertSame($last->id + 1, $next->id);
        $this->assertTheVoidWentThrough($answer, 'a void of the last transfer');
    }

    public function test_a_form_sent_again_and_a_void_of_what_it_made_both_go_through(): void
    {
        $this->books();
        // With no vendor, only the ledger has the two take turns.
        $form = $this->expenseForm(['contact_id' => null], [['3020', 5000]]);
        $draw = $this->recordExpense($form, 'draw');
        $order = ['expense' => $draw->id] + $this->voidOrder('second');

        [$again, $answer] = $this->answerAtTheLedger($order, fn () => $this->recordExpense($form, 'draw'), 'an expense form sent again');
        $this->assertSame([$draw->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertTheVoidWentThrough($answer, 'a void of the expense');
    }

    public function test_a_transfer_form_sent_again_and_a_void_of_what_it_made_both_go_through(): void
    {
        $this->books();
        $transfer = $this->recordTransfer($this->transferForm(), 'transfer');
        $form = $this->transferForm();

        [$again, $answer] = $this->answerAtTheLedger($this->transferVoid($transfer), fn () => $this->recordTransfer($form, 'transfer'), 'a transfer form sent again');
        $this->assertSame([$transfer->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertTheVoidWentThrough($answer, 'a void of the transfer');
    }
}
