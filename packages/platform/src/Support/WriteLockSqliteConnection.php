<?php

namespace Anvil\Platform\Support;

use Illuminate\Database\SQLiteConnection;
use PDO;
use PDOException;
use Throwable;

/**
 * Every SQLite connection of an application on the platform (PlatformServiceProvider
 * registers it). It differs from Laravel's own in one thing: a connection whose
 * transaction_mode is IMMEDIATE takes SQLite's write lock when a transaction begins
 * on every PHP, not only on PHP 8.4 and later.
 *
 * Every save reads before it writes. SQLite's busy timeout does not wait for a
 * transaction that has already read, so of two saves that both began without the
 * lock and read, one fails at once with "database is locked". With the lock taken
 * first, the second waits its turn.
 *
 *  - On PHP 8.4 and later Laravel sends BEGIN IMMEDIATE itself, and nothing here
 *    changes that.
 *  - On PHP 8.3 Laravel ignores transaction_mode and begins with PDO's own
 *    beginTransaction(), which takes no lock. PDO has to begin it there, or its
 *    commit() would say that no transaction is open. So PDO begins, and an update
 *    of no row follows before anything is read: SQLite takes the write lock for an
 *    UPDATE whether or not it matches a row, and waits for it as it does for
 *    BEGIN IMMEDIATE.
 *
 * The update names the migrations table, the one table every installed database
 * has. A database that has none yet (before its first migration) goes on without
 * the lock, and so does one that cannot be written to at all (a read-only file):
 * BEGIN IMMEDIATE begins on such a database too, and reading it must go on working.
 */
class WriteLockSqliteConnection extends SQLiteConnection
{
    /** SQLite's general error code, which "no such table" comes with. */
    private const SQLITE_ERROR = 1;

    /** SQLite's code for a database that cannot be written to. */
    private const SQLITE_READONLY = 8;

    protected function executeBeginTransactionStatement()
    {
        if ($this->frameworkAppliesTheTransactionMode() || strtoupper((string) $this->getConfig('transaction_mode')) !== 'IMMEDIATE') {
            parent::executeBeginTransactionStatement();

            return;
        }

        $pdo = $this->getPdo();
        $pdo->beginTransaction();

        try {
            $this->takeTheWriteLock($pdo);
        } catch (Throwable $error) {
            // Laravel has not counted this transaction yet, so nothing else would end it.
            try {
                $pdo->rollBack();
            } catch (PDOException) {
                // SQLite had ended it already; the first error is the one to report.
            }

            throw $error;
        }
    }

    /** Whether Laravel's own SQLiteConnection applies transaction_mode on this PHP. */
    protected function frameworkAppliesTheTransactionMode(): bool
    {
        return version_compare(PHP_VERSION, '8.4.0', '>=');
    }

    /**
     * Take the write lock in a transaction that has read nothing yet. It is sent past
     * the query log and the query events, as BEGIN is.
     */
    protected function takeTheWriteLock(PDO $pdo): void
    {
        $table = $this->getQueryGrammar()->wrapTable((string) config('database.migrations.table', 'migrations'));

        try {
            $pdo->exec("update {$table} set \"id\" = \"id\" where 1 = 0");
        } catch (PDOException $error) {
            // A database nobody can write to has no writer to wait for.
            if (($error->errorInfo[1] ?? null) === self::SQLITE_READONLY) {
                return;
            }

            // Otherwise only this table's absence is let through: a lock that could not be had is not.
            if (($error->errorInfo[1] ?? null) !== self::SQLITE_ERROR || ($error->errorInfo[2] ?? null) !== 'no such table: '.str_replace('"', '', $table)) {
                throw $error;
            }
        }
    }
}
