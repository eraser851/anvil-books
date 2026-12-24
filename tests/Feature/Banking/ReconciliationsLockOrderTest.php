<?php

namespace Tests\Feature\Banking;

use App\Banking\Reconciliations;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * Finishing a statement and undoing it take one lock, the ledger's, before
 * anything is read; everything after it is read plainly. No other writer's
 * lock is asked for while it is held, so neither can wait in a ring.
 */
class ReconciliationsLockOrderTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    /** @param Closure(): mixed $write */
    private function assertOnlyTheLedgerIsLocked(Closure $write, string $then): void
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
        $this->assertMatchesRegularExpression('/^select \* from [`"]reconciliations[`"]/', $queries[1][0], $then);

        foreach (array_slice($queries, 1) as [$sql, , $level]) {
            $this->assertSame(1, $level, 'all in one transaction');
            $this->assertDoesNotMatchRegularExpression(self::LOCKS, $sql, 'nothing is locked after the ledger');
        }
    }

    public function test_the_ledger_is_the_only_lock_and_a_preview_takes_none(): void
    {
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
        $this->explained(...$this->bankLines([['2027-05-05', -87500], ['2027-05-06', -100]]));
        $form = $this->statementForm('2027-05-07');
        $service = app(Reconciliations::class);
        $this->showLocksInQueries();

        $locked = 0;
        DB::listen(static function (QueryExecuted $query) use (&$locked): void {
            $locked += preg_match(self::LOCKS, strtolower($query->sql));
        });
        $this->assertSame([], $service->preview($form)['refusals']);
        DB::getEventDispatcher()->forget(QueryExecuted::class);
        $this->assertSame(0, $locked);

        $this->assertOnlyTheLedgerIsLocked(static fn () => $service->finish($form, md5('form')), 'then the form\'s own statement');
        $this->assertOnlyTheLedgerIsLocked(static fn () => $service->finish($form, md5('form')), 'then the form\'s own statement');
        $this->assertOnlyTheLedgerIsLocked(static fn () => $service->undo(1, 'Wrong'), 'then the statement');
        $this->assertOnlyTheLedgerIsLocked(static fn () => $service->undo(1, 'Wrong'), 'then the statement');
    }
}
