<?php

namespace Tests\Support;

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
