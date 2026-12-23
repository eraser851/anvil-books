<?php

namespace Tests\Feature\Banking;

use App\Banking\BankStarts;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\GivesBankStarts;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of giving a bank start and taking one off, read from the
 * queries each sends (in the style of ExpensesLockOrderTest): the ledger (the
 * journal sequence's row) is asked for first; the next read is the request
 * key's, or the start's, without a lock; and nothing at all is locked after
 * it, so a writer giving a start can wait for no one while it has the ledger.
 */
class BankStartsLockOrderTest extends TestCase
{
    use GivesBankStarts;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->showLocksInQueries();
    }

    /** @param Closure(): mixed $write */
    private function assertOnlyTheLedgerIsLocked(string $then, Closure $write): void
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = [strtolower($query->sql), $query->bindings, $query->connection->transactionLevel()];
        });

        $write();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        [$sql, $bindings] = $queries[0];
        $this->assertMatchesRegularExpression('/^select \* from [`"]sequences[`"].*for update/s', $sql, 'the ledger first');
        $this->assertContains('journal', $bindings);
        $this->assertMatchesRegularExpression('/^select \* from [`"]'.$then.'[`"]/', $queries[1][0]);

        foreach (array_slice($queries, 1) as [$sql, , $level]) {
            $this->assertSame(1, $level, 'all in one transaction');
            $this->assertDoesNotMatchRegularExpression(self::LOCKS, $sql, 'nothing is locked after the ledger');
        }
    }

    public function test_the_ledger_is_the_only_lock(): void
    {
        $check = $this->moneyLine('2027-04-28', -85000);
        $form = $this->startForm(['outstanding' => [$check->id], 'old_items' => [['date' => '2025-12-22', 'amount_minor' => -4000]]]);
        $start = null;

        $this->assertOnlyTheLedgerIsLocked('bank_starts', function () use ($form, &$start): void {
            $start = $this->giveStart($form);
        });
        $this->assertOnlyTheLedgerIsLocked('bank_starts', fn () => $this->giveStart($form));
        $this->assertOnlyTheLedgerIsLocked('bank_starts', fn () => app(BankStarts::class)->takeOff((int) $start?->id));
        $this->assertOnlyTheLedgerIsLocked('bank_starts', fn () => app(BankStarts::class)->takeOff((int) $start?->id));
    }

    public function test_a_preview_locks_nothing(): void
    {
        $form = $this->startForm();
        $this->assertSame([], $this->locksOf(static fn () => app(BankStarts::class)->preview($form)));
    }
}
