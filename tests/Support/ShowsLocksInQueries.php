<?php

namespace Tests\Support;

use App\Ledger\Sequences;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;

/**
 * For a test that reads the lock order from the queries a write sends. SQLite
 * has no words for a lock in its SQL, so a locking read and a plain one look
 * the same there; with this, a comment says where a query asked for one, and
 * a lock left out or put back is seen on every engine. Used with RunsOnEngines.
 */
trait ShowsLocksInQueries
{
    /** A query that asks for a lock, in any engine's words. */
    private const LOCKS = '/(for update|lock in share mode|for share)/';

    /**
     * The locks a write asks for in its transactions, in order: [table, the
     * first value it looks the row up by, the query].
     *
     * @return list<array{0: string, 1: mixed, 2: string}>
     */
    protected function locksOf(Closure $write): array
    {
        $locks = [];
        DB::listen(static function (QueryExecuted $query) use (&$locks): void {
            $sql = strtolower($query->sql);

            if ($query->connection->transactionLevel() > 0 && preg_match(self::LOCKS, $sql) === 1 && preg_match('/ from [`"](\w+)[`"]/', $sql, $from) === 1) {
                $locks[] = [$from[1], $query->bindings[0] ?? null, $sql];
            }
        });

        try {
            $write();
        } finally {
            DB::getEventDispatcher()->forget(QueryExecuted::class);
        }

        return $locks;
    }

    /**
     * Before the write asks for the ledger it has asked for exactly these
     * contacts, one at a time and in this order, and has not read the lock
     * date (whose last row a close writes after, with the ledger held); with
     * the ledger held it asks for no other contact.
     *
     * @param  list<int>  $contacts
     */
    protected function assertTheContactsAreHeldBeforeTheLedger(string $what, array $contacts, Closure $write): void
    {
        $before = [];
        $held = false;

        foreach ($this->locksOf($write) as [$table, $value]) {
            if ($table === 'sequences' && $value === Sequences::JOURNAL) {
                $held = true;
            } elseif ($table === 'lock_changes') {
                $this->assertTrue($held, "{$what} reads the lock date only once the ledger is held");
            } elseif ($table === 'contacts' && ! $held) {
                $before[] = (int) $value;
            } elseif ($table === 'contacts') {
                $this->assertContains((int) $value, $before, "{$what} asks for no new contact with the ledger held");
            }
        }

        $this->assertTrue($held, "{$what} holds the ledger");
        $this->assertSame($contacts, $before, "{$what} asks for its contacts before the ledger");
    }

    protected function showLocksInQueries(): void
    {
        if (! $this->onMysqlFamily()) {
            DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar
            {
                protected function compileLock(Builder $query, $value)
                {
                    return $value === true ? '/* for update */' : '/* for share */';
                }
            });
        }
    }
}
