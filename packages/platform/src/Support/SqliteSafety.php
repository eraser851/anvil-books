<?php

namespace Anvil\Platform\Support;

/**
 * The two settings that keep a SQLite database safe when more than one process
 * uses it (the server, the desktop app's scheduler, a command):
 *
 *  - a busy timeout of five seconds: a writer that finds the database locked
 *    waits for the other one instead of failing at once with "database is locked";
 *  - write-ahead logging (journal_mode = wal), on this computer's own disk only:
 *    readers and a writer no longer block each other. It keeps two more files
 *    beside the database (<name>-wal and <name>-shm), which need a real local
 *    disk. So it stays off, and the journal goes back to SQLite's ordinary one
 *    (delete), in a container and when the database is on a network drive or in
 *    a synced folder, as far as StorageLocation can tell. The mode is kept in the
 *    database file itself, which is why "off" is written, not just left out.
 *
 * Exports and backups read the database through queries in one transaction, and
 * an import or a restore writes in one, so neither copies the file and neither
 * minds the two extra files. Moving the database by hand does: the three files
 * go together (docs/updates.md).
 *
 * A connection's own busy_timeout or journal_mode, when config/database.php sets
 * one, is left alone: null there means "the platform decides". ANVIL_SQLITE_WAL
 * (config('anvil.sqlite.wal')) decides the journal by hand: "false" keeps
 * write-ahead logging off (the launchers and the container image set it where
 * they know more than the app can see), "true" switches it on regardless.
 */
final class SqliteSafety
{
    public const BUSY_TIMEOUT_MS = 5000;

    /** Fill in the safety settings of every SQLite connection in the configuration. */
    public static function apply(): void
    {
        foreach ((array) config('database.connections', []) as $name => $connection) {
            if (is_array($connection) && ($connection['driver'] ?? null) === 'sqlite') {
                config(['database.connections.'.$name => self::settings($connection)]);
            }
        }
    }

    /**
     * A connection with its safety settings filled in where it leaves them to the
     * platform. A connection that is not SQLite comes back as it is.
     *
     * @param  array<string, mixed>  $connection
     * @return array<string, mixed>
     */
    public static function settings(array $connection): array
    {
        if (($connection['driver'] ?? null) !== 'sqlite') {
            return $connection;
        }

        $connection['busy_timeout'] ??= self::BUSY_TIMEOUT_MS;

        if (! isset($connection['journal_mode'])) {
            $database = (string) ($connection['database'] ?? '');
            $mode = self::journalMode($database, self::inContainer(), self::isInMemory($database) ? null : StorageLocation::risk(dirname($database)), self::asked());

            if ($mode !== null) {
                $connection['journal_mode'] = $mode;
            }
        }

        return $connection;
    }

    /**
     * The journal a database should use: "wal" on this computer's own disk,
     * "delete" (SQLite's ordinary journal) where write-ahead logging must stay
     * off, and null for a database in memory, which has none.
     *
     * @param  bool  $container  whether this runs in a container
     * @param  array{kind: string, reason: string}|null  $risk  what StorageLocation found about the database's folder
     * @param  bool|null  $asked  ANVIL_SQLITE_WAL: true or false when set by hand, null to decide
     */
    public static function journalMode(string $database, bool $container, ?array $risk, ?bool $asked): ?string
    {
        if (self::isInMemory($database)) {
            return null;
        }

        if ($asked !== null) {
            return $asked ? 'wal' : 'delete';
        }

        return $container || $risk !== null ? 'delete' : 'wal';
    }

    /**
     * Whether this runs in a container, as far as a file can say: Docker leaves
     * /.dockerenv and Podman /run/.containerenv. A container made another way
     * (Kubernetes with containerd, for one) leaves neither; the image this
     * project builds sets ANVIL_SQLITE_WAL=false itself for that reason.
     */
    public static function inContainer(): bool
    {
        return DIRECTORY_SEPARATOR === '/' && (@file_exists('/.dockerenv') || @file_exists('/run/.containerenv'));
    }

    /** ANVIL_SQLITE_WAL as true or false, or null when it is not set to either. */
    private static function asked(): ?bool
    {
        $value = config('anvil.sqlite.wal');

        if (is_bool($value)) {
            return $value;
        }

        return match (is_string($value) ? strtolower(trim($value)) : '') {
            'true', '1', 'on', 'yes' => true,
            'false', '0', 'off', 'no' => false,
            default => null,
        };
    }

    private static function isInMemory(string $database): bool
    {
        return $database === '' || $database === ':memory:' || str_contains($database, 'mode=memory');
    }
}
