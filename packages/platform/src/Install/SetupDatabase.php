<?php

namespace Anvil\Platform\Install;

use Anvil\Platform\AtomicFile;
use Anvil\Platform\DatabaseConnection;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Gets the database ready at the end of setup, before the owner account is
 * made in it: it connects, creates the SQLite file if it is missing, and runs
 * the migrations, so a new install needs no command line.
 *
 * The database is either the one the environment names, or the one chosen in
 * the wizard. The chosen one is reached through a connection of its own, named
 * by CONNECTION, for the rest of this request; from the next request on, the
 * application uses it as its default (see Anvil\Platform\Support\LiveConfiguration).
 *
 * Errors from the database driver can name the host and the user, so they are
 * never shown, and only the kind of error and its code are logged.
 *
 * Not final, so tests can stand in for it.
 */
class SetupDatabase
{
    public const CONNECTION = 'anvil_setup';

    /**
     * @param  array<string, string|int>|null  $database  the database section setup will save in settings.json, or null to use the database the environment names
     * @return string the connection to make the owner on
     *
     * @throws InstallException with a sentence that is safe to show
     */
    public function prepare(?array $database): string
    {
        $connection = $database === null ? (string) config('database.default') : $this->register($database);

        try {
            DB::connection($connection)->getPdo();
        } catch (Throwable) {
            throw new InstallException($database === null
                ? 'The database the application uses could not be reached. Check its settings in the environment file, then finish setup again.'
                : 'The database you chose could not be reached. Go back to the database step, check the details (Test connection helps), then finish setup again.');
        }

        $this->migrate($connection);

        return $connection;
    }

    /**
     * Adds a connection for the chosen database. For SQLite, the file is created
     * in the data folder first if it is not there.
     *
     * @param  array<string, string|int>  $database
     *
     * @throws InstallException
     */
    private function register(array $database): string
    {
        if ($database['driver'] === 'sqlite') {
            try {
                AtomicFile::create(DataDirectory::path((string) $database['file']), '');
            } catch (StorageException $exception) {
                throw new InstallException($exception->getMessage());
            }
        }

        $base = (array) config('database.connections.'.$database['driver'], []);

        config(['database.connections.'.self::CONNECTION => DatabaseConnection::config($database, $base)]);
        DB::purge(self::CONNECTION);

        return self::CONNECTION;
    }

    /**
     * Runs "migrate" on the connection. Migrations that already ran are skipped,
     * so finishing again after a failure is safe.
     *
     * @throws InstallException
     */
    private function migrate(string $connection): void
    {
        $output = new BufferedOutput;

        try {
            $exit = Artisan::call('migrate', ['--database' => $connection, '--force' => true], $output);
            $failure = null;
        } catch (Throwable $exception) {
            $exit = 1;
            $failure = $exception;
        }

        if ($exit === 0) {
            return;
        }

        Log::error('Setup could not create the application tables.', [
            'error' => $failure === null ? 'migrate exit '.$exit : $failure::class,
            'code' => $failure instanceof QueryException ? (string) $failure->getCode() : null,
        ]);

        throw new InstallException('Setup could not create the application tables in this database. Check that the database user may create tables, and that the database is empty or already belongs to this application.');
    }
}
