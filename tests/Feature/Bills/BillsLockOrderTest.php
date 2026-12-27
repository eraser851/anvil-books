<?php

namespace Tests\Feature\Bills;

use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Expenses\Receipts;
use App\Models\Receipt;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsBills;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of every write of bills, as far as one engine can show it,
 * read from the queries each sends (in the style of ExpensesLockOrderTest):
 * the vendor's contact row, the bill it names (the voided one of a copy, the
 * one a void voids), the ledger (the journal sequence's row), and only then
 * the request key; nothing else is read before them. The key of a bill is read
 * plainly and so is the largest id, since a void may hold the last bill's row
 * while it waits for the ledger. A file locks the vendor and the bill, and not
 * the ledger. That two writes at once really wait is BillsConcurrencyTest's
 * and BillsTwoProcessTest's.
 */
class BillsLockOrderTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsBills;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
        $this->showLocksInQueries();
    }

    /**
     * The write's first queries read these tables, each locked, in order; then this one by the request key; and no row
     * of a bill or a credit is asked for once the ledger is held.
     *
     * @param  list<string>  $locked
     */
    private function assertItLocks(array $locked, string $keyTable, bool $keyIsLocked, string $key, Closure $write): void
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = [strtolower($query->sql), $query->bindings, $query->connection->transactionLevel()];
        });

        $write();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        foreach ([...$locked, $keyTable] as $index => $table) {
            [$sql, $bindings, $level] = $queries[$index];
            $this->assertMatchesRegularExpression('/^select \* from [`"]'.$table.'[`"]/', $sql, "{$key}: read {$index}");
            $this->assertGreaterThan(0, $level, "{$key}: read {$index} is in the transaction");

            if ($index < count($locked)) {
                $this->assertStringContainsString('for update', $sql, "{$key}: read {$index} asks for a lock");
            } else {
                $this->assertSame(md5($key), $bindings[0], "{$key}: the request key");
                $this->assertSame($keyIsLocked, preg_match(self::LOCKS, $sql) === 1, "{$key}: how the key is read");
            }

            if ($table === 'sequences') {
                $this->assertContains('journal', $bindings);
            }
        }

        foreach (array_slice($queries, count($locked)) as [$sql]) {
            if (preg_match('/^select .*(vendor_bills|vendor_credits|bill_applications|max\()/', $sql) === 1) {
                $this->assertDoesNotMatchRegularExpression(self::LOCKS, $sql, "{$key}: a plain read");
            }
        }
    }

    public function test_a_bill_and_what_is_carried_in_take_the_vendor_and_the_ledger_before_the_key(): void
    {
        $form = $this->billForm(['number' => 'K-2']);
        $this->assertItLocks(['contacts', 'sequences'], 'vendor_bills', false, 'form', fn () => $this->recordBill($form, 'form'));
        $this->assertItLocks(['contacts', 'sequences'], 'vendor_bills', false, 'form', fn () => $this->recordBill($form, 'form'));

        $id = $this->vendor()->id;
        $carriedIn = app(CarriedIn::class);
        $this->assertItLocks(['contacts', 'sequences'], 'vendor_bills', false, 'old', static fn () => $carriedIn->bill(['contact_id' => $id, 'bill_date' => '2027-04-20', 'total_minor' => 100], md5('old')));
        $this->assertItLocks(['contacts', 'sequences'], 'vendor_credits', false, 'credit', static fn () => $carriedIn->credit(['contact_id' => $id, 'credit_date' => '2027-04-20', 'total_minor' => 100], md5('credit')));
    }

    public function test_a_copy_and_a_void_take_the_bill_between_them(): void
    {
        $wrong = $this->recordBill($this->billForm(), 'wrong');
        $this->assertItLocks(['contacts', 'vendor_bills', 'sequences'], 'voids', true, 'void', fn () => $this->voidBill($wrong, key: 'void'));
        $form = app(BillVoids::class)->copyForm($wrong);
        $this->assertItLocks(['contacts', 'vendor_bills', 'sequences'], 'vendor_bills', false, 'copy', fn () => $this->recordBill($form, 'copy'));
    }

    public function test_a_file_takes_the_vendor_and_the_bill_and_not_the_ledger(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $receipts = app(Receipts::class);
        $pdf = $this->receiptPdf();
        $this->assertItLocks(['contacts', 'vendor_bills'], 'receipts', false, 'file', static fn () => $receipts->attach($bill, 'a.pdf', $pdf, md5('file')));
        $receipt = Receipt::query()->sole();
        $sent = [];
        DB::listen(static function (QueryExecuted $query) use (&$sent): void {
            $sent[] = strtolower($query->sql);
        });
        $receipts->remove($receipt, null, md5('off'));
        $locked = array_values(array_filter($sent, static fn (string $sql): bool => preg_match(self::LOCKS, $sql) === 1));
        $this->assertCount(2, $locked);
        $this->assertStringContainsString('contacts', $locked[0]);
        $this->assertStringContainsString('vendor_bills', $locked[1]);
        $this->assertStringNotContainsString('sequences', implode("\n", $sent));
    }
}
