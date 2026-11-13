<?php

namespace Anvil\Platform;

use Anvil\Platform\Support\SqliteSafety;

/**
 * Turns the database section of settings.json into a Laravel connection.
 *
 * The section holds only what setup asks for. Everything else (character set,
 * collation, strict mode, options) comes from the framework's connection of the
 * same driver in config/database.php, passed in as the base. A database URL in
 * the base is dropped, because it would override the saved values. A SQLite
 * connection also gets its safety settings (a busy timeout, and write-ahead
 * logging on a local disk; see SqliteSafety) where the base leaves them unset.
 */
final class DatabaseConnection
{
    /**
     * @param  array<string, string|int>  $database  a database section that SettingsStore accepts
     * @param  array<string, mixed>  $base  the framework's connection for the same driver
     * @return array<string, mixed>
     */
    public static function config(array $database, array $base = []): array
    {
        if ($database['driver'] === 'sqlite') {
            return SqliteSafety::settings([
                'prefix' => '',
                'foreign_key_constraints' => true,
                ...$base,
                'driver' => 'sqlite',
                'url' => null,
                'database' => DataDirectory::path((string) $database['file']),
            ]);
        }

        return [
            'prefix' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'strict' => true,
            ...$base,
            'driver' => $database['driver'],
            'url' => null,
            'unix_socket' => '',
            'host' => $database['host'],
            'port' => $database['port'],
            'database' => $database['database'],
            'username' => $database['username'],
            'password' => $database['password'],
        ];
    }
}
