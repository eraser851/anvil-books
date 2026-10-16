<?php

namespace Anvil\Core;

use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/**
 * Guard packs: optional, engine-only SQL (triggers and checks) kept in
 * database/guards/{engine}/. Ordinary migrations never contain such SQL; a
 * pack is applied on purpose, with "php artisan anvil:guards:apply".
 *
 * Only the folder named like the connection's driver is ever read, and only
 * for MySQL ("mysql") and MariaDB ("mariadb"). SQL from any other folder is
 * never selected and never run, whatever the folder is called.
 *
 * Files are applied in name order (plain byte order, so use zero-padded
 * numbers such as 0001_name.sql). Each file is sent to the server whole, as one
 * batch, so it may hold several statements and a trigger body with semicolons,
 * and it must not use the mysql client's DELIMITER command. Files should be
 * safe to run again (DROP TRIGGER IF EXISTS before CREATE TRIGGER).
 */
final class GuardPack
{
    /** The engines that have a guard pack folder. */
    public const ENGINES = ['mysql', 'mariadb'];

    public function __construct(private readonly string $basePath) {}

    /** The folder that holds the engine folders, for example database/guards. */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /** Whether a connection driver has a guard pack folder. */
    public static function supports(string $driver): bool
    {
        return in_array($driver, self::ENGINES, true);
    }

    /**
     * The guard pack engine of a connection: its driver when that is mysql or
     * mariadb, otherwise null (SQLite and everything else have no pack).
     *
     * @throws RuntimeException for the mysql driver connected to a MariaDB
     *                          server, because neither pack would be the right one
     */
    public static function engineOf(Connection $connection): ?string
    {
        $driver = $connection->getDriverName();

        if (! self::supports($driver)) {
            return null;
        }

        if ($driver === 'mysql' && method_exists($connection, 'isMaria') && $connection->isMaria()) {
            throw new RuntimeException(
                'This connection uses the mysql driver but the server is MariaDB. '
                .'Set DB_CONNECTION=mariadb, so that the MariaDB guard pack is the one chosen.'
            );
        }

        return $driver;
    }

    /** The folder of one engine's pack, or null when the driver has no pack. */
    public function directory(string $driver): ?string
    {
        return self::supports($driver)
            ? rtrim($this->basePath, '/\\').DIRECTORY_SEPARATOR.$driver
            : null;
    }

    /**
     * The *.sql files of one engine's pack, as full paths in name order. Empty
     * for a driver without a pack, a missing folder or a folder with no SQL.
     * Sub-folders and other file types are ignored.
     *
     * @return list<string>
     */
    public function files(string $driver): array
    {
        $directory = $this->directory($driver);

        if ($directory === null || ! is_dir($directory)) {
            return [];
        }

        $names = [];

        foreach (scandir($directory) ?: [] as $entry) {
            if (is_file($directory.DIRECTORY_SEPARATOR.$entry)
                && strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'sql') {
                $names[] = $entry;
            }
        }

        usort($names, static fn (string $a, string $b): int => strcmp($a, $b));

        return array_map(static fn (string $name): string => $directory.DIRECTORY_SEPARATOR.$name, $names);
    }

    /**
     * Run the connection's own pack, in name order, and stop at the first file
     * that fails. Does nothing for SQLite or any other engine without a pack.
     *
     * @param  (callable(string): void)|null  $onFile  called with each file name before it runs
     * @return list<string> the names of the files that were applied
     *
     * @throws RuntimeException naming the file that failed
     */
    public function apply(Connection $connection, ?callable $onFile = null): array
    {
        $engine = self::engineOf($connection);

        if ($engine === null) {
            return [];
        }

        $applied = [];

        foreach ($this->files($engine) as $path) {
            $name = basename($path);
            $sql = file_get_contents($path);

            if ($sql === false) {
                throw new RuntimeException("Guard file {$name} cannot be read.");
            }

            $sql = ltrim($sql, "\xEF\xBB\xBF");

            if (trim($sql) === '') {
                continue;
            }

            if ($onFile !== null) {
                $onFile($name);
            }

            try {
                $connection->unprepared($sql);
            } catch (Throwable $e) {
                throw new RuntimeException("Guard file {$name} failed: ".$e->getMessage(), 0, $e);
            }

            $applied[] = $name;
        }

        return $applied;
    }
}
