<?php

namespace App\Ledger;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What a locking read sees on MariaDB, made the same as on MySQL.
 *
 * Every writer here follows one rule: it may read before it takes the
 * ledger's writer lock (Numbering::holdLedger()), and once it has the lock it
 * decides from locking reads, which see the newest committed rows (see
 * Posting::existing() and Lock::closedThrough()). MySQL works that way, and
 * so did MariaDB.
 *
 * MariaDB 11.6.2 and later turn `innodb_snapshot_isolation` on by default.
 * With it on, a request that read a row, then waited for another request to
 * finish, is refused when its next locking read meets a row the other one
 * changed ("Record has changed since last read", error 1020), and everything
 * it did is rolled back. Two people posting at the same moment would then
 * leave the second with an error, where the rule above has it go on and
 * decide from what the first one wrote.
 *
 * So each connection to a MariaDB server that has the setting turns it off
 * for itself (the session; the server and other applications are left as
 * they are). MySQL has no such setting, and SQLite lets one writer in at a
 * time; nothing is done for them.
 */
final class LockingReads
{
    /** The setting, as MariaDB names it. */
    public const SETTING = 'innodb_snapshot_isolation';

    /**
     * Have this connection's locking reads see the newest committed rows.
     * Does nothing on a server that isn't MariaDB or doesn't have the
     * setting, and never throws: a server that can't be reached, or that
     * refuses the change, shows itself in the request's own queries.
     */
    public static function seeNewestRows(Connection $connection): void
    {
        if (! $connection instanceof MySqlConnection) {
            return;
        }

        try {
            if (! $connection->isMaria() || self::setting($connection) !== 'ON') {
                return;
            }
        } catch (Throwable) {
            return;
        }

        try {
            $connection->statement('set session '.self::SETTING.' = OFF');
        } catch (Throwable $refused) {
            Log::warning('MariaDB did not let this connection turn '.self::SETTING.' off; two writers at the same moment may leave the second with error 1020.', ['error' => $refused->getMessage()]);
        }
    }

    /** "ON" or "OFF" for this connection, or null when the server has no such setting (MySQL, SQLite, an older MariaDB). */
    public static function setting(Connection $connection): ?string
    {
        if (! $connection instanceof MySqlConnection) {
            return null;
        }

        $rows = $connection->select("show session variables like '".self::SETTING."'");

        if ($rows === []) {
            return null;
        }

        $row = array_change_key_case((array) $rows[0]);

        return strtoupper((string) ($row['value'] ?? ''));
    }
}
