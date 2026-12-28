<?php

namespace Tests\Feature\Expenses;

use App\Expenses\Receipts;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Transfer;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsExpenses;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of every write of expenses, as far as one engine can show it,
 * read from the queries each sends (in the style of InvoicingLockOrderTest):
 * the vendor's contact row, the document it names (the expense a refund or a
 * copy names, the one a void voids), the ledger (the journal sequence's row),
 * and only then the request key; nothing else is read before them. A transfer
 * names no contact, so it takes the ledger first. A receipt added or taken off
 * locks the contact and the document, takes no ledger, and reads its key
 * plainly. Each of the reads before the key must also ask for a lock: a plain read
 * first, then a wait, is refused by MariaDB once the first writer commits. The
 * key of an expense or a transfer is read plainly, since a void of that
 * document may hold its row while it waits for the ledger.
 * SQLite has no such words in its SQL, so here a comment says where a query
 * asked for one, and a lock left out is seen on every engine. That two writes
 * at once really wait is ExpensesConcurrencyTest's and ExpensesTwoProcessTest's.
 */
class ExpensesLockOrderTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsExpenses;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->showLocksInQueries();
    }

    /**
     * The write's first reads, in order, are of these tables, the last by the request key; and the largest id, which
     * its new row's follows, is read without a lock. A copy first asks, plainly and before its transaction, whether the
     * voided expense answers a schedule's date (App\Recurring\CopyAnswers).
     *
     * @param  list<string>  $tables
     * @param  Closure(): (Expense|Transfer|DocumentVoid)  $write
     */
    private function assertItReadsFirst(array $tables, string $key, Closure $write, bool $isACopy = false): void
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = [strtolower($query->sql), $query->bindings, $query->connection->transactionLevel()];
        });

        $write();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        if ($isACopy) {
            [$sql, , $level] = array_shift($queries);
            $this->assertStringContainsString('schedule_occurrences', $sql);
            $this->assertSame([0, 0], [$level, preg_match(self::LOCKS, $sql)], 'read plainly, before the transaction');
        }

        $first = array_slice($queries, 0, count($tables));

        foreach ($tables as $index => $table) {
            [$sql, $bindings] = $first[$index];
            $this->assertMatchesRegularExpression('/^select \* from [`"]'.$table.'[`"]/', $sql, "read {$index}");

            if ($index < count($tables) - 1) {
                $this->assertMatchesRegularExpression('/for update/', $sql, "read {$index} asks for a lock");
            } elseif ($table === 'voids') {
                $this->assertMatchesRegularExpression(self::LOCKS, $sql, 'a void is looked for by its key with a shared lock');
            } else {
                $this->assertDoesNotMatchRegularExpression(self::LOCKS, $sql, 'a document is looked for by its key without asking for its row');
            }

            if ($index === count($tables) - 1) {
                $this->assertSame(md5($key), $bindings[0], 'the request key');
            } elseif ($table === 'sequences') {
                $this->assertContains('journal', $bindings);
            }
        }

        foreach ($queries as [$sql]) {
            if (str_contains($sql, 'max(')) {
                // A lock on the table's last row could wait for a void that holds it and waits for the ledger.
                $this->assertDoesNotMatchRegularExpression('/(for update|lock in share mode|for share)/', $sql, 'the largest id is a plain read');
            }
        }
    }

    public function test_the_vendor_then_the_expense_named_then_the_ledger_then_the_request_key(): void
    {
        // The forms are made first, since making one reads the books.
        $form = $this->expenseForm();
        $draw = $this->expenseForm(['contact_id' => null]);
        $linked = $this->expenseForm(['refunds_expense_id' => $this->recordExpense($form, 'charge')->id]);

        $this->assertItReadsFirst(['contacts', 'sequences', 'expenses'], 'vendor', fn () => $this->recordExpense($form, 'vendor'));
        $this->assertItReadsFirst(['sequences', 'expenses'], 'none', fn () => $this->recordExpense($draw, 'none'));
        $this->assertItReadsFirst(['contacts', 'expenses', 'sequences', 'expenses'], 'linked', fn () => $this->recordRefund($linked, 'linked'));
        $this->assertItReadsFirst(['contacts', 'sequences', 'expenses'], 'rebate', fn () => $this->recordRefund($form, 'rebate'));
    }

    public function test_a_copy_a_tax_payment_and_a_transfer(): void
    {
        $this->collectTax(504, '2027-05-03', 1);
        $wrong = $this->recordExpense($this->expenseForm(), 'wrong');
        $this->voidOf($wrong);
        $copy = $this->expenseForm(['copied_from_expense_id' => $wrong->id]);
        $noVendor = $this->expenseForm(['copied_from_expense_id' => $wrong->id, 'contact_id' => null]);
        $tax = $this->taxForm();
        $transfer = $this->transferForm();

        $this->assertItReadsFirst(['contacts', 'expenses', 'sequences', 'expenses'], 'copy', fn () => $this->recordExpense($copy, 'copy'), true);
        $this->assertItReadsFirst(['expenses', 'sequences', 'expenses'], 'no vendor', fn () => $this->recordExpense($noVendor, 'no vendor'), true);
        $this->assertItReadsFirst(['contacts', 'sequences', 'expenses'], 'tax', fn () => $this->recordTaxPayment($tax, 'tax'));
        $this->assertItReadsFirst(['sequences', 'transfers'], 'transfer', fn () => $this->recordTransfer($transfer, 'transfer'));
    }

    public function test_a_void_takes_the_contact_the_document_and_the_ledger(): void
    {
        $this->collectTax(504, '2027-05-03', 1);
        $withContact = [$this->recordExpense($this->expenseForm(), 'charge'), $this->recordRefund($this->expenseForm(), 'refund'), $this->recordTaxPayment($this->taxForm(), 'tax')];
        $draw = $this->recordExpense($this->expenseForm(['contact_id' => null], [['3020', 5000]]), 'draw');
        $transfer = $this->recordTransfer($this->transferForm(), 'transfer');

        foreach ($withContact as $document) {
            $this->assertItReadsFirst(['contacts', 'expenses', 'sequences', 'voids'], "void {$document->id}", fn () => $this->voidOf($document, key: "void {$document->id}"));
        }

        $this->assertItReadsFirst(['expenses', 'sequences', 'voids'], 'void draw', fn () => $this->voidOf($draw, key: 'void draw'));
        $this->assertItReadsFirst(['transfers', 'sequences', 'voids'], 'void transfer', fn () => $this->voidOf($transfer, key: 'void transfer'));
    }

    /**
     * What a receipt's write sends: these tables locked, in order; then, with no lock, this table read by the request
     * key; and the ledger's lock never asked for.
     *
     * @param  list<string>  $locked
     * @param  int  $before  how many plain reads come first, outside the transaction
     */
    private function assertAReceiptLocks(array $locked, string $keyTable, string $key, int $before, Closure $write): void
    {
        $queries = [];
        $levels = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries, &$levels): void {
            $queries[] = [strtolower($query->sql), $query->bindings];
            $levels[] = $query->connection->transactionLevel();
        });

        $write();
        DB::getEventDispatcher()->forget(QueryExecuted::class);
        $locks = '/(for update|lock in share mode|for share)/';

        foreach (array_slice($levels, 0, $before) as $level) {
            $this->assertSame(0, $level, 'the reads before the locks are outside the transaction');
        }

        foreach ([...$locked, $keyTable] as $index => $table) {
            [$sql, $bindings] = $queries[$before + $index];
            $this->assertMatchesRegularExpression('/^select \* from [`"]'.$table.'[`"]/', $sql, "read {$index}");
            $this->assertSame(1, $levels[$before + $index]);

            if ($index === count($locked)) {
                $this->assertSame(md5($key), $bindings[0], 'the request key');
            } else {
                $this->assertMatchesRegularExpression($locks, $sql, "read {$index} asks for a lock");
            }
        }

        foreach (array_slice($queries, $before + count($locked)) as [$sql]) {
            $this->assertDoesNotMatchRegularExpression($locks, $sql, 'nothing is locked after the document');
        }

        $this->assertStringNotContainsString('sequences', implode("\n", array_column($queries, 0)), 'the ledger is not taken');
    }

    public function test_a_receipt_locks_the_contact_and_the_document_and_not_the_ledger(): void
    {
        $charge = $this->recordExpense($this->expenseForm(), 'charge');
        $draw = $this->recordExpense($this->expenseForm(['contact_id' => null], [['3020', 5000]]), 'draw');
        $transfer = $this->recordTransfer($this->transferForm(), 'transfer');
        $receipts = app(Receipts::class);
        $pdf = $this->receiptPdf();

        foreach ([[$charge, ['contacts', 'expenses'], 1], [$draw, ['expenses'], 1], [$transfer, ['transfers'], 0]] as [$document, $locked, $before]) {
            $key = $document->label();
            $this->assertAReceiptLocks($locked, 'receipts', $key, 0, static fn () => $receipts->attach($document, 'a.pdf', $pdf, md5($key)));
            $receipt = Receipt::query()->where('request_key', md5($key))->firstOrFail();
            $this->assertAReceiptLocks($locked, 'receipt_removals', $key, $before, static fn () => $receipts->remove($receipt, null, md5($key)));
        }
    }

    public function test_files_given_with_a_form_change_nothing_of_its_order(): void
    {
        $form = $this->expenseForm(['receipts' => [['name' => 'a.pdf', 'bytes' => $this->receiptPdf()]]]);
        $transfer = $this->transferForm(['receipts' => [['name' => 'a.pdf', 'bytes' => $this->receiptPdf()]]]);
        $this->assertItReadsFirst(['contacts', 'sequences', 'expenses'], 'form', fn () => $this->recordExpense($form, 'form'));
        $this->assertItReadsFirst(['sequences', 'transfers'], 'transfer', fn () => $this->recordTransfer($transfer, 'transfer'));
        $this->assertSame(2, Receipt::query()->count());
    }
}
