<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPaymentRuns;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\CreditUses;
use App\Expenses\Receipts;
use App\Models\BillApplication;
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
 * the vendor's contact row, the bills it names (the voided one of a copy, the
 * one a void voids), then the payments, credits or refund it names, the ledger
 * (the journal sequence's row), and only then the request key; nothing else is
 * read before them. The key of a bill is read plainly and so is the largest
 * id, since a void may hold the last bill's row while it waits for the ledger.
 * A file locks the vendor and the bill, and not the ledger. A payment run does
 * the same for each vendor, in a transaction of its own. That two writes at
 * once really wait is BillsConcurrencyTest's and BillsTwoProcessTest's.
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
     * of a bill or a credit is asked for once the ledger is held. A copy first asks, before its transaction, whether the
     * voided bill answers a schedule's date (App\Recurring\CopyAnswers).
     *
     * @param  list<string>  $locked
     */
    private function assertItLocks(array $locked, string $keyTable, bool $keyIsLocked, string $key, Closure $write, bool $isACopy = false): void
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
            if (preg_match('/^select .*(vendor_bills|vendor_credits|bill_payments|vendor_credit_refunds|vendor_credit_draws|bill_applications|max\()/', $sql) === 1) {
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
        $this->assertItLocks(['contacts', 'vendor_bills', 'sequences'], 'vendor_bills', false, 'copy', fn () => $this->recordBill($form, 'copy'), true);
    }

    public function test_what_settles_a_bill_takes_the_vendor_the_bills_what_it_draws_on_and_the_ledger(): void
    {
        [$one, $two] = [$this->recordBill($this->billForm(), 'one'), $this->recordBill($this->billForm(), 'two')];
        $form = $this->billPaymentForm(['amount_minor' => 9000, 'keep_credit' => true], [[$two, 1000], [$one, 1000]]);
        $this->assertItLocks(['contacts', 'vendor_bills', 'sequences'], 'bill_payments', false, 'pay', fn () => $this->payBills($form, 'pay'));
        $payment = $this->payBills($form, 'pay');
        $credit = $this->creditForm(['vendor_bill_id' => $one->id]);
        $this->assertItLocks(['contacts', 'vendor_bills', 'sequences'], 'vendor_credits', false, 'a credit', fn () => $this->recordCredit($credit, 'a credit'));
        $other = $this->recordCredit($this->creditForm(), 'for none');

        $uses = $this->useForm([[$other, $two, 100], [$payment, $one, 100]]);
        $this->assertItLocks(['contacts', 'vendor_bills', 'bill_payments', 'vendor_credits', 'sequences'], 'bill_applications', false, 'use', static fn () => app(CreditUses::class)->record($uses, md5('use')));
        $refund = $this->creditRefundForm([[$other, 100], [$payment, 100]]);
        $this->assertItLocks(['contacts', 'bill_payments', 'vendor_credits', 'sequences'], 'vendor_credit_refunds', false, 'refund', fn () => $this->refundCredit($refund, 'refund'));
    }

    public function test_a_run_takes_each_vendor_its_bills_and_the_ledger_in_a_transaction_of_its_own(): void
    {
        $corliss = $this->vendor('Corliss Fuel and Auto');
        [$keyline, $keylineToo, $first] = [$this->recordBill($this->billForm(), 'one'), $this->recordBill($this->billForm(), 'two'), $this->recordBill($this->billForm(['contact_id' => $corliss->id]), 'three')];
        $form = [
            'payment_date' => '2027-05-10', 'account_id' => $this->accountId('1010'), 'method' => 'check',
            'bills' => array_map(static fn (int $id): array => ['vendor_bill_id' => $id, 'owed_minor' => 5000], [$keylineToo->id, $keyline->id, $first->id]),
        ];
        $level = DB::transactionLevel();
        $sent = [];
        DB::listen(static function (QueryExecuted $query) use (&$sent): void {
            $sql = strtolower($query->sql);

            if (preg_match('/ from [`"](contacts|vendor_bills|sequences|bill_payments)[`"]/', $sql, $from) === 1) {
                $sent[] = [$from[1], $query->connection->transactionLevel(), preg_match(self::LOCKS, $sql) === 1, $query->bindings];
            }
        });
        app(BillPaymentRuns::class)->record($form, md5('run'));
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        // Which vendor each bill is of is read before any transaction, and locks nothing.
        $this->assertSame([['vendor_bills', $level, false], ['contacts', $level, false]], array_map(static fn (array $of): array => array_slice($of, 0, 3), array_slice($sent, 0, 2)));

        foreach ([[$corliss->id, [$first->id]], [$this->vendor()->id, [$keyline->id, $keylineToo->id]]] as [$vendor, $bills]) {
            $starts = array_values(array_filter(array_keys($sent), static fn (int $at): bool => $sent[$at][0] === 'contacts' && $sent[$at][2] && (int) $sent[$at][3][0] === $vendor))[0];
            $this->assertSame([
                ['contacts', $level + 1, true, [$vendor]],
                ['vendor_bills', $level + 1, true, $bills],
                ['sequences', $level + 1, true, ['journal']],
                ['bill_payments', $level + 1, false, [BillPaymentRuns::requestKey(md5('run'), $vendor)]],
            ], array_map(static fn (array $of): array => [$of[0], $of[1], $of[2], $of[0] === 'sequences' ? [$of[3][0]] : array_values($of[3])], array_slice($sent, $starts, 4)));
        }
    }

    public function test_the_bills_a_payment_names_are_locked_in_id_order(): void
    {
        [$one, $two] = [$this->recordBill($this->billForm(), 'one'), $this->recordBill($this->billForm(), 'two')];
        $sent = null;
        DB::listen(static function (QueryExecuted $query) use (&$sent): void {
            if ($sent === null && str_contains($query->sql, 'vendor_bills')) {
                $sent = [strtolower($query->sql), $query->bindings];
            }
        });
        $this->payBills($this->billPaymentForm(['amount_minor' => 2000], [[$two, 1000], [$one, 1000]]), 'pay');
        $this->assertMatchesRegularExpression('/order by [`"]id[`"] asc/', $sent[0]);
        $this->assertSame([$one->id, $two->id], $sent[1]);
    }

    public function test_the_voids_of_what_settles_a_bill_take_the_vendor_and_the_document(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $payment = $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'pay');
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $refund = $this->refundCredit($this->creditRefundForm([[$credit, 100]]), 'refund');

        foreach (['bill_payments' => $payment, 'vendor_credit_refunds' => $refund, 'vendor_credits' => $credit] as $table => $document) {
            $this->assertItLocks(['contacts', $table, 'sequences'], 'voids', true, "void {$table}", fn () => $this->voidIt($document, key: "void {$table}"));
        }

        $copy = app(BillVoids::class)->copyForm($payment);
        $this->assertItLocks(['contacts', 'vendor_bills', 'bill_payments', 'sequences'], 'bill_payments', false, 'copy', fn () => $this->payBills($copy, 'copy'));
        $copy = app(BillVoids::class)->copyForm($credit);
        $this->assertItLocks(['contacts', 'vendor_credits', 'sequences'], 'vendor_credits', false, 'credit copy', fn () => $this->recordCredit($copy, 'credit copy'));
    }

    public function test_taking_off_locks_what_the_application_names(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'pay');
        $application = BillApplication::query()->sole();
        $sent = [];
        DB::listen(static function (QueryExecuted $query) use (&$sent): void {
            if ($query->connection->transactionLevel() > 0) {
                $sent[] = strtolower($query->sql);
            }
        });
        $this->takeOff($application);

        foreach (['contacts', 'vendor_bills', 'bill_payments', 'sequences'] as $index => $table) {
            $this->assertMatchesRegularExpression('/^select \* from [`"]'.$table.'[`"].*for update/', $sent[$index]);
        }

        $this->assertMatchesRegularExpression('/^select \* from [`"]bill_applications[`"] where [`"]request_key[`"]/', $sent[4], 'the key is read once the ledger is held');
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
