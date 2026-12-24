<?php

namespace Tests\Feature\Banking;

use App\Banking\BankMatches;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of a match and of taking one off, read from the queries each
 * sends (as BankImportsLockOrderTest does): the ledger first; then a plain
 * read; and nothing at all is locked after it.
 */
class BankMatchesLockOrderTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    /** @param Closure(): mixed $write */
    private function assertOnlyTheLedgerIsLocked(Closure $write): void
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
        $this->assertMatchesRegularExpression('/^select \* from [`"]bank_matches[`"]/', $queries[1][0], 'then the form\'s own match');

        foreach (array_slice($queries, 1) as [$sql, , $level]) {
            $this->assertSame(1, $level, 'all in one transaction');
            $this->assertDoesNotMatchRegularExpression(self::LOCKS, $sql, 'nothing is locked after the ledger');
        }
    }

    public function test_the_ledger_is_the_only_lock(): void
    {
        $this->startExpenseBooks();
        $check = $this->moneyLine('2027-04-28', -85000);
        $start = $this->giveStart($this->startForm(['outstanding' => [$check->id]]));
        [$bank, $other] = $this->bankLines([['2027-05-05', -87500], ['2027-05-06', -100]]);
        $form = $this->matchForm([$bank], [$start->items->sole(), $this->moneyLine('2027-05-05', -2500)]);
        $second = ['fields' => $this->matchForm([$other], [$this->moneyLine('2027-05-06', -100)]), 'request_key' => md5('second')];
        $service = app(BankMatches::class);
        $this->showLocksInQueries();
        $match = null;

        $this->assertOnlyTheLedgerIsLocked(static function () use ($service, $form, &$match): void {
            $match = $service->make($form, md5('form'));
        });
        $this->assertOnlyTheLedgerIsLocked(static fn () => $service->make($form, md5('form')));
        $this->assertOnlyTheLedgerIsLocked(static fn () => $service->confirm([$second]));
        $this->assertOnlyTheLedgerIsLocked(static fn () => $service->takeOff((int) $match?->id));
        $this->assertOnlyTheLedgerIsLocked(static fn () => $service->takeOff((int) $match?->id));
    }
}
