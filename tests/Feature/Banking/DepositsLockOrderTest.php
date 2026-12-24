<?php

namespace Tests\Feature\Banking;

use App\Banking\Deposits;
use App\Invoicing\DocumentVoids;
use App\Ledger\Sequences;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of a deposit, of its void, and of the void of a payment it
 * may hold, read from the queries each sends (as InvoicingLockOrderTest does):
 *
 *  - a deposit: its payments' rows, one at a time in id order, whatever the
 *    form's order; the ledger; then nothing more, and only now a plain read,
 *    the request key's first. It asks for no contact, no other deposit's row
 *    and no void's;
 *  - its void: its own row, the ledger, then the voids;
 *  - a payment's void asks, with the ledger held, for the deposits' lines and
 *    voids that name the payment, and never for a deposit's row, which that
 *    deposit's void may hold while it waits for the ledger.
 */
class DepositsLockOrderTest extends TestCase
{
    use MakesDeposits;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
    }

    /** @return list<array{0: string, 1: array<int, mixed>}> the selects a write sends inside its transaction */
    private function readsOf(Closure $write): array
    {
        $reads = [];
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if ($query->connection->transactionLevel() > 0 && str_starts_with(strtolower($query->sql), 'select')) {
                $reads[] = [strtolower($query->sql), $query->bindings];
            }
        });

        try {
            $write();
        } finally {
            DB::getEventDispatcher()->forget(QueryExecuted::class);
        }

        return $reads;
    }

    /** Nothing is read plainly before the ledger is held, and the request key is the first thing read after. */
    private function assertTheKeyComesFirstAfterTheLedger(string $key, Closure $write): void
    {
        $held = false;

        foreach ($this->readsOf($write) as [$sql, $bindings]) {
            if ($held) {
                $this->assertContains($key, $bindings, 'the request key is read first once the ledger is held');
                $this->assertDoesNotMatchRegularExpression(self::LOCKS, $sql, 'and plainly');

                return;
            }

            $this->assertMatchesRegularExpression(self::LOCKS, $sql, 'nothing is read plainly before the ledger is held');
            $held = str_contains($sql, 'sequences') && in_array(Sequences::JOURNAL, $bindings, true);
        }

        $this->fail('The ledger was not held.');
    }

    /** @return list<array{string, mixed}> table and first value of each lock, one line each, the ledger's repeats left out */
    private function order(Closure $write): array
    {
        $order = array_map(static fn (array $lock): array => [$lock[0], $lock[1]], $this->locksOf($write));

        return array_values(array_filter($order, static fn (array $lock, int $at): bool => $lock !== ['sequences', 'journal'] || array_search($lock, $order, true) === $at, ARRAY_FILTER_USE_BOTH));
    }

    public function test_a_deposit_asks_for_its_payments_in_id_order_then_the_ledger_and_nothing_after(): void
    {
        [$one, $two, $three] = [$this->payment(), $this->payment(), $this->payment()];
        $form = $this->depositForm([$three, $one, $two], [['6030', -5]]);
        $this->showLocksInQueries();
        $this->assertTheKeyComesFirstAfterTheLedger(md5('a'), fn () => $this->deposit($form, 'a'));
        $this->voidDeposit(app(Deposits::class)->byRequestKey(md5('a')));

        $locks = $this->order(fn () => $this->deposit(['deposit_date' => '2027-05-10'] + $form, 'b'));
        $this->assertSame([['customer_payments', $one->id], ['customer_payments', $two->id], ['customer_payments', $three->id], ['sequences', 'journal']], array_slice($locks, 0, 4));
        $after = array_unique(array_column(array_slice($locks, 4), 0));
        $this->assertSame([], array_values(array_intersect($after, ['contacts', 'customer_payments', 'deposits', 'deposit_lines', 'voids', 'invoices', 'expenses'])), 'nothing another writer holds while it waits for the ledger');

        // With no payment the ledger is the first.
        $this->assertSame(['sequences', 'journal'], $this->order(fn () => $this->deposit($this->depositForm([], [['8010', 5]]), 'c'))[0]);
        // The same form again asks for the same, and stops there.
        $this->assertSame([['customer_payments', $one->id], ['customer_payments', $two->id], ['customer_payments', $three->id], ['sequences', 'journal']], $this->order(fn () => $this->deposit(['deposit_date' => '2027-05-10'] + $form, 'b')));
    }

    public function test_a_deposits_void_asks_for_its_own_row_then_the_ledger_then_the_voids(): void
    {
        $deposit = $this->deposit($this->depositForm([$this->payment()]));
        $this->showLocksInQueries();
        $locks = $this->order(fn () => $this->voidDeposit($deposit));
        $this->assertSame([['deposits', $deposit->id], ['sequences', 'journal'], ['voids', md5("void deposit {$deposit->id}")], ['voids', 'deposit']], array_slice($locks, 0, 4));
        $this->assertSame([], array_values(array_intersect(array_column(array_slice($locks, 4), 0), ['contacts', 'customer_payments', 'deposits', 'deposit_lines'])));
    }

    public function test_a_payments_void_asks_for_the_deposits_lines_and_voids_never_for_a_deposit(): void
    {
        $payment = $this->payment();
        $deposit = $this->deposit($this->depositForm([$payment]));
        $this->voidDeposit($deposit);
        $this->showLocksInQueries();
        $locks = $this->order(fn () => $this->voidPayment($payment));
        $ledger = array_search(['sequences', 'journal'], $locks, true);
        $this->assertSame(['contacts', 'customer_payments'], array_column(array_slice($locks, 0, $ledger), 0));
        $after = array_slice($locks, $ledger + 1);
        $this->assertContains(['deposit_lines', $payment->id], $after);
        $this->assertGreaterThan(array_search(['deposit_lines', $payment->id], $after, true), array_search(['voids', 'deposit'], $after, true), 'the lines, then their deposits\' voids');
        $this->assertNotContains('deposits', array_column($locks, 0));

        // A page that only asks takes none of these locks (the lock date is read as it always was).
        $standing = $this->payment();
        $this->deposit($this->depositForm([$standing]));
        $asked = [];
        $locks = $this->locksOf(function () use ($standing, &$asked): void {
            DB::transaction(function () use ($standing, &$asked): void {
                $asked = app(DocumentVoids::class)->refusals(DocumentVoids::CUSTOMER_PAYMENT, $standing->id, '2027-05-10');
            });
        });
        $this->assertCount(1, $asked);
        $this->assertSame([], array_values(array_diff(array_column($locks, 0), ['lock_changes'])));
    }
}
