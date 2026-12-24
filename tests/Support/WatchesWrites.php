<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * What a request or a service sends the database, for the house rule that a
 * question writes nothing, and that a refusal uses up no id: MySQL and MariaDB
 * do not give back the ids of rows rolled back, and SQLite, where most tests
 * run, does, so there the rows left behind would show nothing.
 */
trait WatchesWrites
{
    private const WRITES = '/^\s*(insert|update|delete|replace)\b/i';

    /**
     * Every transaction begun, and every insert, update and delete sent.
     *
     * @param  Closure(): mixed  $do
     * @return list<string>
     */
    protected function writesOf(Closure $do): array
    {
        $sent = [];
        DB::listen(static function (QueryExecuted $query) use (&$sent): void {
            if (preg_match(self::WRITES, $query->sql) === 1) {
                $sent[] = $query->sql;
            }
        });
        Event::listen(TransactionBeginning::class, static function () use (&$sent): void {
            $sent[] = 'begin';
        });

        try {
            $do();
        } finally {
            Event::forget(QueryExecuted::class);
            Event::forget(TransactionBeginning::class);
        }

        return $sent;
    }

    /**
     * The inserts that a transaction, or a savepoint of one, made and then rolled back.
     *
     * @param  Closure(): mixed  $do
     * @return list<string>
     */
    protected function insertsRolledBackIn(Closure $do): array
    {
        /** @var array<int, list<string>> $open the inserts made at each level that is open */
        $open = [];
        $back = [];
        DB::listen(static function (QueryExecuted $query) use (&$open): void {
            if (($level = $query->connection->transactionLevel()) > 0 && preg_match('/^\s*insert\b/i', $query->sql) === 1) {
                $open[$level][] = $query->sql;
            }
        });
        Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event) use (&$open): void {
            $open[$event->connection->transactionLevel()] = [];
        });
        // Each comes once the level is one lower: a savepoint's inserts are then its transaction's.
        Event::listen(TransactionCommitted::class, static function (TransactionCommitted $event) use (&$open): void {
            $level = $event->connection->transactionLevel();

            if ($level > 0) {
                $open[$level] = [...$open[$level] ?? [], ...$open[$level + 1] ?? []];
            }

            unset($open[$level + 1]);
        });
        Event::listen(TransactionRolledBack::class, static function (TransactionRolledBack $event) use (&$open, &$back): void {
            foreach (array_keys($open) as $level) {
                if ($level > $event->connection->transactionLevel()) {
                    array_push($back, ...$open[$level]);
                    unset($open[$level]);
                }
            }
        });

        try {
            $do();
        } finally {
            foreach ([QueryExecuted::class, TransactionBeginning::class, TransactionCommitted::class, TransactionRolledBack::class] as $event) {
                Event::forget($event);
            }
        }

        return $back;
    }
}
