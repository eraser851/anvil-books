<?php

namespace Anvil\Platform\Support;

use Anvil\Platform\AppKey;
use Anvil\Platform\DatabaseConnection;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\StorageException;
use Illuminate\Contracts\Foundation\Application;

/**
 * Settings that come from the data folder instead of the environment. They are
 * applied early, while the application registers its services (see
 * AnvilServiceProvider), so pages and artisan commands see the same values.
 *
 *  - The application key. When APP_KEY is not set, the key in app.key in the
 *    data folder is used. A web request creates that file the first time; a
 *    command only reads it, so "php artisan key:generate" still works as usual.
 *  - The database. When the environment does not name a database
 *    (config('anvil.database_from_environment') is false), the database that
 *    setup saved in settings.json becomes the default connection.
 *  - Every SQLite connection gets a busy timeout, and write-ahead logging on
 *    this computer's own disk (see SqliteSafety).
 *  - Before setup has finished, the rate limiter keeps its counts in files,
 *    because the database may have no tables yet.
 */
final class LiveConfiguration
{
    public static function apply(Application $app): void
    {
        self::useAppKeyFromDataFolder(create: ! $app->runningInConsole());
        self::useDatabaseFromSettings($app);
        SqliteSafety::apply();
        self::countRateLimitsInFilesBeforeSetup();
    }

    /** When APP_KEY is not set, use the key in app.key, making it first if $create says so. */
    public static function useAppKeyFromDataFolder(bool $create): void
    {
        if ((string) config('app.key') !== '') {
            return;
        }

        $keys = new AppKey;

        try {
            $key = $create ? $keys->readOrCreate() : $keys->read();
        } catch (StorageException) {
            // The data folder cannot be written. Setup explains this (see InstallGuard).
            $key = null;
        }

        if ($key !== null) {
            config(['app.key' => $key]);
        }
    }

    /** When the environment names no database, connect to the one setup saved. */
    public static function useDatabaseFromSettings(Application $app): void
    {
        if (config('anvil.database_from_environment')) {
            return;
        }

        $database = (new SettingsStore)->database();

        if ($database === null) {
            return;
        }

        $name = (string) $database['driver'];

        config([
            "database.connections.{$name}" => DatabaseConnection::config($database, (array) config("database.connections.{$name}", [])),
            'database.default' => $name,
        ]);

        // Only matters if something connected before this ran (a test, for example).
        if ($app->resolved('db')) {
            $app['db']->purge($name);
        }
    }

    /** Before setup, keep rate-limit counts in files rather than a database table. */
    public static function countRateLimitsInFilesBeforeSetup(): void
    {
        if (config('cache.limiter') !== null || config('cache.default') !== 'database') {
            return;
        }

        if (! (new InstallState)->isInstalled()) {
            config(['cache.limiter' => 'file']);
        }
    }
}
