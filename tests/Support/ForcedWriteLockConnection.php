<?php

namespace Tests\Support;

use Anvil\Platform\Support\WriteLockSqliteConnection;
use PDO;

/**
 * The platform's SQLite connection as it works on PHP 8.3, on any PHP: it says that
 * Laravel does not apply transaction_mode, so the lock is taken by the update of no
 * row. It also counts how often that was asked for.
 */
class ForcedWriteLockConnection extends WriteLockSqliteConnection
{
    public int $locksAskedFor = 0;

    protected function frameworkAppliesTheTransactionMode(): bool
    {
        return false;
    }

    protected function takeTheWriteLock(PDO $pdo): void
    {
        $this->locksAskedFor++;

        parent::takeTheWriteLock($pdo);
    }
}
