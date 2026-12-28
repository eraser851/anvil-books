<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Ledger\Reversal;
use App\Ledger\Sequences;
use App\Models\BankLine;
use App\Models\CustomerPayment;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsFromBankLines;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of recording from a bank line, of a payment the bank
 * returned, and of the check that stops a void, read from the queries each
 * sends:
 *
 *  - recording takes the kind's own locks in its own order (contact, named
 *    documents, the ledger) and nothing before them, not even a plain read;
 *  - with the ledger held it asks for no row another writer holds while it
 *    waits for the ledger;
 *  - a return takes its payment's void's: the customer, the invoices it paid,
 *    the payment, the ledger. The void reads something plainly before the
 *    ledger, so all that decides after it is read with a lock.
 */
class BankRecordingsLockOrderTest extends TestCase
{
    use RecordsFromBankLines;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    /** Rows a writer holds before it asks for the ledger, so that nobody who has the ledger may ask for them anew. */
    private const HELD_WHILE_WAITING = ['contacts', 'invoices', 'customer_payments', 'customer_refunds', 'credit_notes', 'write_offs', 'expenses', 'transfers', 'deposits'];

    /** What decides whether a bank line, or a payment's return, may go through. */
    private const DECIDES = ['bank_starts', 'bank_start_removals', 'bank_matches', 'bank_match_lines', 'bank_match_removals', 'bank_lines', 'bank_import_removals', 'reconciliations', 'reconciliation_undos', 'deposit_lines'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    /**
     * What a write reads and asks for in its transaction, before the ledger is held and after.
     *
     * @param  Closure(): mixed  $write
     * @return array{0: list<array{string, bool, mixed, array<int, mixed>}>, 1: list<array{string, bool, mixed, array<int, mixed>}>} table, whether it asks for a lock, the first value, all of them
     */
    private function readsAround(Closure $write): array
    {
        $reads = [[], []];
        $held = 0;
        $locks = self::LOCKS;
        DB::listen(static function (QueryExecuted $query) use (&$reads, &$held, $locks): void {
            $sql = strtolower($query->sql);

            if ($query->connection->transactionLevel() === 0 || preg_match('/^select.*? from [`"](\w+)[`"]/s', $sql, $from) !== 1) {
                return;
            }

            if ($from[1] === 'sequences' && in_array(Sequences::JOURNAL, $query->bindings, true)) {
                $held = 1;

                return;
            }

            $reads[$held][] = [$from[1], preg_match($locks, $sql) === 1, $query->bindings[0] ?? null, $query->bindings];
        });

        try {
            $write();
        } finally {
            DB::getEventDispatcher()->forget(QueryExecuted::class);
        }

        $this->assertSame(1, $held, 'the ledger was held');

        return $reads;
    }

    /** @return array<string, list<string>> */
    private static function locksBeforeTheLedger(): array
    {
        return [
            'expense' => ['contacts'],
            'vendor_refund' => ['contacts', 'expenses'],
            'transfer' => [],
            'sales_tax_payment' => ['contacts'],
            'customer_payment' => ['contacts', 'invoices'],
            'customer_refund' => ['contacts'],
            'deposit' => ['customer_payments'],
        ];
    }

    #[DataProvider('kinds')]
    public function test_each_kind_takes_its_own_locks_then_the_ledger_and_nothing_more(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $fields = $this->fieldsOf($kind, $amount);

        if ($kind === RecordAs::VendorRefund) {
            $fields['refunds_expense_id'] = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-05']), 'refunded')->id;
        }

        $this->showLocksInQueries();
        [$before, $after] = $this->readsAround(fn () => $this->recordFrom($line, $kind, $fields));
        $this->assertSame(self::locksBeforeTheLedger()[$kind->value], array_column($before, 0));
        $this->assertNotContains(false, array_column($before, 1), 'nothing is read plainly before the ledger is held');
        $this->assertAsksForNothingAnotherHolds($before, $after);

        // The same form again asks for the same, and finds the match with a lock.
        [$again, $then] = $this->readsAround(fn () => $this->recordFrom($line, $kind, $fields));
        $this->assertSame($before, $again);
        $this->assertContains(['bank_matches', true, substr(hash('sha256', "bank-line|{$line->id}|{$kind->value}|0"), 0, 32)], array_map(static fn (array $read): array => array_slice($read, 0, 3), $then));
    }

    /**
     * An expense that copies another asks for both: the contact, the one copied, the ledger. Before them it asks whether
     * the one copied answers a schedule's date (App\Recurring\CopyAnswers), with a lock since a transaction is open.
     */
    public function test_an_expense_that_copies_one_asks_for_it_before_the_ledger(): void
    {
        $copied = $this->recordExpense($this->expenseForm(), 'copied');
        $this->voidOf($copied);
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        $fields = ['copied_from_expense_id' => $copied->id] + $this->fieldsOf(RecordAs::Expense, -4200);
        $this->showLocksInQueries();
        [$before, $after] = $this->readsAround(fn () => $this->recordFrom($line, RecordAs::Expense, $fields));
        $this->assertSame([['schedule_occurrences', true, 'expense'], ['contacts', true, $this->vendor()->id], ['expenses', true, $copied->id]], array_map(static fn (array $read): array => array_slice($read, 0, 3), $before));
        $this->assertAsksForNothingAnotherHolds($before, $after);
    }

    /**
     * @param  list<array{string, bool, mixed, array<int, mixed>}>  $before
     * @param  list<array{string, bool, mixed, array<int, mixed>}>  $after
     */
    private function assertAsksForNothingAnotherHolds(array $before, array $after): void
    {
        $held = array_map(static fn (array $read): string => "{$read[0]} {$read[2]}", $before);

        foreach ($after as [$table, $locked, $value]) {
            // Its own request key is the one thing asked for last, and only a request with the same key holds it.
            $key = is_string($value) && preg_match('/\A[0-9a-f]{32}\z/', $value) === 1;
            $this->assertFalse($locked && ! $key && in_array($table, self::HELD_WHILE_WAITING, true) && ! in_array("{$table} {$value}", $held, true), "with the ledger held, {$table} {$value} is asked for");
        }
    }

    public function test_a_return_takes_the_voids_locks_and_reads_what_decides_with_one(): void
    {
        [$in, $one, $two] = $this->bankLines([['2027-05-04', 4200], ['2027-05-07', -4200], ['2027-05-07', -10000]]);
        $straight = CustomerPayment::query()->findOrFail($this->recordFrom($in, RecordAs::CustomerPayment)->document_id);
        $waited = $this->payment();
        $this->deposit($this->depositForm([$waited]));
        $this->finishStatement('1010', '2027-05-05');
        $this->showLocksInQueries();

        foreach ([[$one, $straight, ['contacts', 'invoices', 'customer_payments']], [$two, $waited, ['contacts', 'customer_payments']]] as [$line, $payment, $asked]) {
            /** @var BankLine $line */
            [$before, $after] = $this->readsAround(static fn () => app(ReturnedPayments::class)->record($line, $payment, 0));
            $new = (int) DB::table('bank_match_lines')->max('ledger_line_id');
            $this->assertSame($asked, array_column(array_filter($before, static fn (array $read): bool => $read[1]), 0));
            $this->assertSame(['applications'], array_values(array_unique(array_column(array_filter($before, static fn (array $read): bool => ! $read[1]), 0))), 'which is why the rest is read with a lock');
            $this->assertAsksForNothingAnotherHolds($before, $after);

            // The voids of the customer's own credits are read plainly, as 0.7 does: the customer's row, held before the first plain read, keeps them.
            // And the line just posted, which nobody else has yet, is asked about plainly.
            foreach ($after as [$table, $locked, $value, $values]) {
                $this->assertFalse(! $locked && ! in_array($new, $values, true) && (in_array($table, self::DECIDES, true) || ($table === 'voids' && $value === 'deposit')), "with the ledger held, {$table} is read plainly");
            }
        }
    }

    /** The rule asks with locks for the bank's rows, and never for a document's, when a void or a reversal is written. */
    public function test_the_check_reads_the_banks_rows_with_a_lock_under_the_ledger(): void
    {
        [$line, $other] = $this->bankLines([['2027-05-06', -4200], ['2027-05-06', -300]]);
        $match = $this->recordFrom($line, RecordAs::Expense);
        $expense = $this->documentOf($match);
        $this->takeOff($match);
        $money = $this->moneyLine('2027-05-05', -300);
        $this->takeOff($this->makeMatch($this->matchForm([$other], [$money])));
        $this->showLocksInQueries();

        foreach ([fn () => $this->voidAny($expense), static fn () => app(Reversal::class)->reverse($money->entry_id, '2027-05-10', 'Wrong')] as $write) {
            [$before, $after] = $this->readsAround($write);
            $this->assertSame([], array_values(array_intersect(array_column($before, 0), self::DECIDES)));
            $this->assertAsksForNothingAnotherHolds($before, $after);
            $asked = array_filter($after, static fn (array $read): bool => in_array($read[0], ['bank_match_lines', 'bank_match_removals', 'bank_start_items', 'bank_starts'], true));
            $this->assertNotSame([], $asked);
            $this->assertNotContains(false, array_column($asked, 1));
        }
    }
}
