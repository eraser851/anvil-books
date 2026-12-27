<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Ledger\Sequences;
use App\Models\BillPayment;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBillsFromBankLines;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of the two kinds of bills recorded from a bank line, and of a
 * payment of bills the bank returned, read from the queries each sends, as
 * BankRecordingsLockOrderTest reads the older ones: their own service's locks,
 * then the ledger, with nothing of the bank's asked for before it, and with the
 * ledger held no row that another writer holds while it waits.
 */
class BillsAtTheBankLockOrderTest extends TestCase
{
    use RecordsBillsFromBankLines;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    private const HELD_WHILE_WAITING = ['contacts', 'vendor_bills', 'bill_payments', 'vendor_credits', 'vendor_credit_refunds', 'expenses', 'customer_payments', 'deposits'];

    private const DECIDES = ['bank_starts', 'bank_start_removals', 'bank_matches', 'bank_match_lines', 'bank_match_removals', 'bank_lines', 'bank_import_removals', 'reconciliations', 'reconciliation_undos'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillsAtTheBank();
    }

    /**
     * The tables a write locks before the ledger, in order, once it has been checked that it reads nothing of the bank's
     * before the ledger, reads what decides with a lock after it, and then asks for no row it does not hold already.
     *
     * @param  Closure(): mixed  $write
     * @return list<string> "table first-value"
     */
    private function lockedBeforeTheLedger(Closure $write): array
    {
        [$held, $before, $after] = [false, [], []];
        $locks = self::LOCKS;
        DB::listen(static function (QueryExecuted $query) use (&$held, &$before, &$after, $locks): void {
            $sql = strtolower($query->sql);

            if ($query->connection->transactionLevel() === 0 || preg_match('/^select.*? from [`"](\w+)[`"]/s', $sql, $from) !== 1) {
                return;
            }

            if ($from[1] === 'sequences' && in_array(Sequences::JOURNAL, $query->bindings, true)) {
                $held = true;
            } elseif ($held) {
                $after[] = [$from[1], preg_match($locks, $sql) === 1, $query->bindings];
            } else {
                $before[] = [$from[1], preg_match($locks, $sql) === 1, $query->bindings];
            }
        });

        try {
            $write();
        } finally {
            DB::getEventDispatcher()->forget(QueryExecuted::class);
        }

        $this->assertTrue($held, 'the ledger was held');
        $this->assertSame([], array_values(array_intersect(array_column($before, 0), self::DECIDES)), 'nothing of the bank\'s is read before the ledger is held');
        $locked = [];

        foreach ($before as [$table, $asks, $values]) {
            foreach ($asks ? array_filter($values, is_int(...)) : [] as $value) {
                $locked[] = "{$table} {$value}";
            }
        }

        $new = (int) DB::table('bank_match_lines')->max('ledger_line_id');

        foreach ($after as [$table, $asks, $values]) {
            $key = is_string($values[0] ?? null) && preg_match('/\A[0-9a-f]{32}\z/', $values[0]) === 1;

            foreach ($asks && ! $key && in_array($table, self::HELD_WHILE_WAITING, true) ? array_filter($values, is_int(...)) : [] as $value) {
                $this->assertContains("{$table} {$value}", $locked, "with the ledger held, {$table} {$value} is asked for");
            }

            // The line just posted, which nobody else has yet, is asked about plainly.
            $this->assertFalse(! $asks && ! in_array($new, $values, true) && in_array($table, self::DECIDES, true), "with the ledger held, {$table} is read plainly");
        }

        return $locked;
    }

    public function test_a_payment_of_bills_takes_the_vendor_its_bills_by_id_the_copied_one_and_the_ledger(): void
    {
        $copied = $this->paidBills();
        $this->voidIt($copied);
        [$one, $two] = [$this->billOf(3000), $this->billOf(2000)];
        [$line] = $this->bankLines([['2027-05-06', -5000]]);
        $fields = ['contact_id' => $this->vendor()->id, 'method' => 'other', 'keep_credit' => false, 'copied_from_bill_payment_id' => $copied->id,
            'applications' => [['vendor_bill_id' => $two->id, 'amount_minor' => 2000], ['vendor_bill_id' => $one->id, 'amount_minor' => 3000]]];
        $this->showLocksInQueries();
        $asked = ["contacts {$this->vendor()->id}", "vendor_bills {$one->id}", "vendor_bills {$two->id}", "bill_payments {$copied->id}"];
        $record = fn () => $this->recordFrom($line, RecordAs::BillPayment, $fields);
        $this->assertSame($asked, $this->lockedBeforeTheLedger($record));
        $this->assertSame($asked, $this->lockedBeforeTheLedger($record), 'the same form again asks for the same');
    }

    public function test_a_refund_of_a_credit_takes_the_vendor_what_it_draws_on_and_the_ledger(): void
    {
        [$line] = $this->bankLines([['2027-05-06', 2000]]);
        $fields = $this->fieldsOfBills(RecordAs::VendorCreditRefund, 2000);
        $this->showLocksInQueries();
        $this->assertSame(["contacts {$this->vendor()->id}", "vendor_credits {$fields['draws'][0]['from_id']}"], $this->lockedBeforeTheLedger(fn () => $this->recordFrom($line, RecordAs::VendorCreditRefund, $fields)));
    }

    public function test_a_returned_payment_takes_the_voids_locks(): void
    {
        [$out, $back] = $this->bankLines([['2027-05-05', -5000], ['2027-05-07', 5000]]);
        $payment = $this->madeOf($this->recordFrom($out, RecordAs::BillPayment, $this->fieldsOfBills(RecordAs::BillPayment, -5000)));
        $this->assertInstanceOf(BillPayment::class, $payment);
        $this->finishStatement('1010', '2027-05-06');
        $this->showLocksInQueries();
        $this->assertSame(["contacts {$payment->contact_id}", "bill_payments {$payment->id}"], $this->lockedBeforeTheLedger(fn () => $this->bankReturns($back, $payment)));
    }
}
