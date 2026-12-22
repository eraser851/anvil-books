<?php

namespace Tests\Feature\Expenses;

use App\Expenses\Receipts;
use App\Expenses\VendorRefunds;
use App\Ledger\Numbering;
use App\Ledger\Refused;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\Transfer;
use Closure;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Expenses, refunds, transfers and voids at once, where the engine allows it (MySQL and
 * MariaDB; SQLite lets one writer in at a time, so every test here is skipped
 * on it), in the style of SettlementConcurrencyTest: the first runs inside an
 * open transaction on the default connection; a second connection tries at the
 * same time and must wait (its lock wait is cut to one second); once the first
 * commits, the second goes ahead and sees what the first did.
 *
 * Covered: the same expense form sent twice at once (one expense, one entry);
 * two expenses to different vendors, and two to none, at once (the second
 * waits for the ledger, then takes the next id and number); and two refunds of
 * one expense that together are more than it (the second waits on the vendor's
 * row, then is refused); a void and a refund of the same expense, each first;
 * two voids of one expense, the same and a different one; a transfer and an
 * expense (the ledger alone makes them take turns); and an expense and a
 * transfer recorded while another connection holds the last row of their table,
 * as a void waiting for the ledger does, which they must not wait for. And
 * receipts: the same file and the same form at once, an eleventh behind a
 * tenth, two documents' at once (neither waits), one behind a void, and one
 * while another connection holds the ledger, which it does not wait for.
 */
class ExpensesConcurrencyTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsExpenses;
    use RunsOnEngines;

    private const SECOND = 'second_writer';

    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->startExpenseBooks();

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

    public function test_the_same_expense_form_sent_twice_at_once_gives_one_expense(): void
    {
        $this->books();
        $form = $this->expenseForm();
        $entries = LedgerEntry::query()->count();

        DB::beginTransaction();
        $first = $this->recordExpense($form, 'form');
        $this->assertTheSecondWriterWaits(fn () => $this->recordExpense($form, 'form'), 'the same form');
        DB::commit();

        $again = $this->asTheSecondWriter(fn () => $this->recordExpense($form, 'form'));
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame([1, $entries + 1], [Expense::query()->count(), LedgerEntry::query()->count()]);
    }

    public function test_two_expenses_at_once_happen_one_after_the_other(): void
    {
        $this->books();
        $forms = [
            'different vendors' => [$this->expenseForm(), $this->expenseForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id])],
            'no vendor' => [$this->expenseForm(['contact_id' => null]), $this->expenseForm(['contact_id' => null])],
        ];

        foreach ($forms as $what => [$one, $other]) {
            DB::beginTransaction();
            $first = $this->recordExpense($one, "{$what} first");
            $this->assertTheSecondWriterWaits(fn () => $this->recordExpense($other, "{$what} second"), $what);
            DB::commit();

            $second = $this->asTheSecondWriter(fn () => $this->recordExpense($other, "{$what} second"));
            // The id is chosen under the ledger's lock, never given by the table, so it is the next one.
            $this->assertSame($first->id + 1, $second->id, $what);
            $this->assertSame((int) substr($this->entryOf($first)->number, 2) + 1, (int) substr($this->entryOf($second)->number, 2), "{$what}: the numbers have no gap");
        }

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_two_refunds_of_one_expense_at_once_never_give_back_more_than_it(): void
    {
        $this->books();
        $expense = $this->recordExpense($this->expenseForm(), 'charge');
        $form = $this->expenseForm(['amount_minor' => 3000, 'refunds_expense_id' => $expense->id]);

        DB::beginTransaction();
        $this->recordRefund($form, 'first');
        $this->assertTheSecondWriterWaits(fn () => $this->recordRefund($form, 'second'), 'a second refund of the same expense');
        DB::commit();

        try {
            $this->asTheSecondWriter(fn () => $this->recordRefund($form, 'second'));
            $this->fail('the second refund sees the first and is refused');
        } catch (Refused $refused) {
            $this->assertSame(['refund_over_expense'], $refused->reasons());
        }

        $this->assertSame(2000, app(VendorRefunds::class)->leftToRefund($expense));
        $this->assertSame(1, Expense::query()->where('kind', Expense::KIND_VENDOR_REFUND)->count());
    }

    /** @param Closure(): mixed $do */
    private function assertTheSecondWriterIsRefused(string $reason, Closure $do, string $what): void
    {
        try {
            $this->asTheSecondWriter($do);
            $this->fail("{$what}: it sees what the first did and is refused");
        } catch (Refused $refused) {
            $this->assertSame([$reason], $refused->reasons(), $what);
        }
    }

    public function test_a_void_and_a_refund_of_the_same_expense_at_once_are_never_both_made(): void
    {
        $this->books();
        $charge = fn (string $key): Expense => $this->recordExpense($this->expenseForm(), $key);
        $voids = DocumentVoid::query()->count();

        $first = $charge('refunded first');
        $form = $this->expenseForm(['refunds_expense_id' => $first->id]);
        DB::beginTransaction();
        $this->recordRefund($form, 'refund');
        $this->assertTheSecondWriterWaits(fn () => $this->voidOf($first), 'a void of an expense being refunded');
        DB::commit();
        $this->assertTheSecondWriterIsRefused('refund_names_expense', fn () => $this->voidOf($first), 'the void');
        $this->assertSame($voids, DocumentVoid::query()->count());

        $second = $charge('voided first');
        $form = $this->expenseForm(['refunds_expense_id' => $second->id]);
        DB::beginTransaction();
        $this->voidOf($second);
        $this->assertTheSecondWriterWaits(fn () => $this->recordRefund($form, 'late refund'), 'a refund of an expense being voided');
        DB::commit();
        $this->assertTheSecondWriterIsRefused('refund_link_not_allowed', fn () => $this->recordRefund($form, 'late refund'), 'the refund');
        $this->assertSame(0, Expense::query()->where('refunds_expense_id', $second->id)->count());
    }

    public function test_two_voids_of_one_document_at_once_give_one(): void
    {
        $this->books();
        $documents = [
            'an expense' => $this->recordExpense($this->expenseForm(), 'charge'),
            'an expense with no vendor' => $this->recordExpense($this->expenseForm(['contact_id' => null], [['3020', 5000]]), 'draw'),
            'a transfer' => $this->recordTransfer($this->transferForm(), 'transfer'),
        ];

        foreach ($documents as $what => $document) {
            $entries = LedgerEntry::query()->count();
            DB::beginTransaction();
            $first = $this->voidOf($document, key: "{$what} form");
            $this->assertTheSecondWriterWaits(fn () => $this->voidOf($document, key: "{$what} form"), "{$what}: the same void");
            DB::commit();

            foreach (["{$what} form", "{$what} new form"] as $key) {
                $again = $this->asTheSecondWriter(fn () => $this->voidOf($document, key: $key));
                $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], $what);
            }

            $this->assertTheSecondWriterIsRefused('already_void', fn () => $this->voidOf($document, reason: 'Another reason', key: "{$what} other"), $what);
            $this->assertSame($entries + 1, LedgerEntry::query()->count(), $what);
        }
    }

    public function test_a_transfer_and_an_expense_at_once_happen_one_after_the_other(): void
    {
        $this->books();
        $expense = $this->expenseForm();
        $transfer = $this->transferForm();

        DB::beginTransaction();
        $first = $this->recordExpense($expense, 'expense');
        $this->assertTheSecondWriterWaits(fn () => $this->recordTransfer($transfer, 'transfer'), 'a transfer behind an expense');
        DB::commit();
        $second = $this->asTheSecondWriter(fn () => $this->recordTransfer($transfer, 'transfer'));
        $this->assertSame((int) substr($this->entryOf($first)->number, 2) + 1, (int) substr($this->entryOf($second)->number, 2), 'the numbers have no gap');

        DB::beginTransaction();
        $this->recordTransfer($transfer, 'another transfer');
        $this->assertTheSecondWriterWaits(fn () => $this->recordExpense($expense, 'another expense'), 'an expense behind a transfer');
        DB::commit();
        $this->assertTrue($this->asTheSecondWriter(fn () => $this->recordExpense($expense, 'another expense'))->wasRecentlyCreated);

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_new_document_does_not_wait_for_a_void_that_holds_the_last_one(): void
    {
        $this->books();
        $expense = $this->recordExpense($this->expenseForm(), 'last');
        $transfer = $this->recordTransfer($this->transferForm(), 'last transfer');
        $other = $this->expenseForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]);
        $form = $this->transferForm();

        // What a void holds while it waits for the ledger: were the new document to want it too, neither could go on.
        DB::beginTransaction();
        Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
        Transfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

        $this->assertSame($expense->id + 1, $this->asTheSecondWriter(fn () => $this->recordExpense($other, 'new'))->id);
        $this->assertSame($transfer->id + 1, $this->asTheSecondWriter(fn () => $this->recordTransfer($form, 'new transfer'))->id);
        DB::rollBack();
    }

    private function attach(Expense|Transfer $document, string $words, string $key): Receipt
    {
        return app(Receipts::class)->attach($document, "{$words}.pdf", $this->receiptPdf($words), md5($key));
    }

    public function test_the_same_file_added_twice_at_once_gives_one_receipt(): void
    {
        $this->books();

        foreach (['an expense' => $this->recordExpense($this->expenseForm(), 'charge'), 'a transfer' => $this->recordTransfer($this->transferForm(), 'transfer')] as $what => $document) {
            DB::beginTransaction();
            $first = $this->attach($document, $what, "{$what} form");
            $this->assertTheSecondWriterWaits(fn () => $this->attach($document, $what, "{$what} other form"), "{$what}: the same file");
            DB::commit();

            foreach (["{$what} form", "{$what} other form"] as $key) {
                $again = $this->asTheSecondWriter(fn () => $this->attach($document, $what, $key));
                $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], $what);
            }

            $this->assertCount(1, Receipts::of($document));

            // And taken off twice at once, once.
            DB::beginTransaction();
            $removal = app(Receipts::class)->remove($first, null, md5("{$what} remove"));
            $this->assertTheSecondWriterWaits(fn () => app(Receipts::class)->remove($first, null, md5("{$what} remove too")), "{$what}: the same removal");
            DB::commit();
            $this->assertSame($removal->id, $this->asTheSecondWriter(fn () => app(Receipts::class)->remove($first, null, md5("{$what} remove too")))->id);
        }
    }

    public function test_two_files_at_once_never_make_an_eleventh_receipt(): void
    {
        $this->books();
        $expense = $this->recordExpense($this->expenseForm(), 'charge');

        foreach (range(1, 9) as $number) {
            $this->attach($expense, "Page {$number}", "page {$number}");
        }

        DB::beginTransaction();
        $this->attach($expense, 'Page 10', 'page 10');
        $this->assertTheSecondWriterWaits(fn () => $this->attach($expense, 'Page 11', 'page 11'), 'an eleventh');
        DB::commit();
        $this->assertTheSecondWriterIsRefused('receipt_limit', fn () => $this->attach($expense, 'Page 11', 'page 11'), 'an eleventh');
        $this->assertCount(10, Receipts::of($expense));
    }

    public function test_a_receipt_and_a_void_of_the_same_expense_happen_one_after_the_other(): void
    {
        $this->books();
        $first = $this->recordExpense($this->expenseForm(), 'voided first');
        $second = $this->recordExpense($this->expenseForm(), 'receipt first');

        DB::beginTransaction();
        $this->voidOf($first);
        $this->assertTheSecondWriterWaits(fn () => $this->attach($first, 'Why', 'why'), 'a receipt behind a void');
        DB::commit();
        $this->assertTrue($this->asTheSecondWriter(fn () => $this->attach($first, 'Why', 'why'))->wasRecentlyCreated, 'a void expense takes it');

        DB::beginTransaction();
        $this->attach($second, 'Paper', 'paper');
        $this->assertTheSecondWriterWaits(fn () => $this->voidOf($second), 'a void behind a receipt');
        DB::commit();
        $this->assertTrue($this->asTheSecondWriter(fn () => $this->voidOf($second))->wasRecentlyCreated);
        $this->assertSame([1, 1], [Receipts::of($first)->count(), Receipts::of($second)->count()]);
    }

    public function test_receipts_of_two_documents_wait_neither_for_each_other_nor_for_the_ledger(): void
    {
        $this->books();
        $expense = $this->recordExpense($this->expenseForm(), 'charge');
        $transfer = $this->recordTransfer($this->transferForm(), 'transfer');

        // The first holds the ledger too, as a posting in progress does.
        DB::beginTransaction();
        app(Numbering::class)->holdLedger();
        $this->attach($expense, 'One', 'one');
        $other = $this->asTheSecondWriter(fn () => $this->attach($transfer, 'Two', 'two'));
        $this->attach($expense, 'Three', 'three');
        DB::commit();

        $this->assertTrue($other->wasRecentlyCreated);
        $this->assertSame([2, 1], [Receipts::of($expense)->count(), Receipts::of($transfer)->count()]);
    }
}
