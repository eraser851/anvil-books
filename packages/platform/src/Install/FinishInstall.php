<?php

namespace Anvil\Platform\Install;

use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\SetupCode;
use Anvil\Platform\StorageException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * The last step of setup. In this order:
 *
 *  1. gets the database ready (see SetupDatabase): the one the environment
 *     names, or the one chosen in the wizard; it is created if it is a SQLite
 *     file, and the migrations run;
 *  2. then, as one unit:
 *       - creates the owner in its `users` table (the password is already hashed),
 *         with the application's user model (auth.providers.users.model);
 *       - writes `settings.json` in the data folder: the chosen database (unless
 *         the environment names one), then what each of the product's setup steps
 *         saves (see SetupSteps; in Books, the business name and address and the
 *         chart-of-accounts choice);
 *       - writes the `install.json` marker, which makes the site count as installed;
 *  3. deletes the setup code.
 *
 * If step 2 fails, the owner is not kept and no marker is written, so setup can
 * simply be tried again: the migrations that already ran are skipped the next
 * time. No chart of accounts is built yet.
 */
final class FinishInstall
{
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly InstallState $state,
        private readonly SetupDatabase $database,
        private readonly SetupCode $code,
    ) {}

    /**
     * @throws InstallException setup cannot finish, with a message to show
     * @throws StorageException a file in the data folder could not be written
     */
    public function __invoke(Wizard $wizard): void
    {
        $database = $wizard->data('database');
        $owner = $wizard->data('owner');
        $answers = [];

        foreach (SetupSteps::all() as $step) {
            $answers[$step->settingsKey()] = [$step, $wizard->data($step->name())];
        }

        if ($wizard->firstIncomplete() !== 'done' || $database === null || $owner === null || in_array(null, array_column($answers, 1), true)) {
            throw new InstallException('Some of the steps are not finished yet.');
        }

        $chosen = Wizard::databaseIsChosenByEnvironment() ? null : self::databaseSettings($database);

        $connection = $this->database->prepare($chosen);

        $this->checkUsersTable($connection);

        $settings = [
            ...($chosen === null ? [] : ['database' => $chosen]),
            ...array_map(static fn (array $step): mixed => $step[0]->settingsValue($step[1]), $answers),
        ];

        DB::connection($connection)->transaction(function () use ($connection, $owner, $settings): void {
            $users = (string) config('auth.providers.users.model');

            $users::on($connection)->create([
                'name' => $owner['name'],
                'email' => Str::lower($owner['email']),
                'password' => $owner['password_hash'],
            ]);

            $this->settings->write($settings);
            $this->state->markInstalled();
        });

        $this->code->forget();
    }

    /** The database must have the `users` table now, and no owner yet. */
    private function checkUsersTable(string $connection): void
    {
        try {
            $hasTable = Schema::connection($connection)->hasTable('users');
            $hasUsers = $hasTable && DB::connection($connection)->table('users')->exists();
        } catch (Throwable) {
            // The text of a database error can name the host and the user, so it is not shown.
            throw new InstallException('The database could not be read after its tables were made. Try finishing setup again.');
        }

        if (! $hasTable) {
            throw new InstallException('The database has no users table, so the owner account cannot be saved. Try finishing setup again.');
        }

        if ($hasUsers) {
            throw new InstallException('This database already has a user account. Setup will not add a second owner to it. Use an empty database, or remove the account first.');
        }
    }

    /**
     * The database section of settings.json, from the database step. Importing
     * an export during setup (see ImportInstall) saves the same section.
     *
     * @param  array<string, mixed>  $database
     * @return array<string, string|int>
     */
    public static function databaseSettings(array $database): array
    {
        if (! in_array($database['driver'] ?? null, SettingsStore::DRIVERS, true)) {
            throw new InstallException('The database step needs to be done again. Go back to it, choose where your data is kept, then finish setup.');
        }

        if ($database['driver'] === 'sqlite') {
            return ['driver' => 'sqlite', 'file' => $database['file']];
        }

        $password = '';

        if (isset($database['secret'])) {
            $password = Wizard::unseal($database['secret']);

            if ($password === null) {
                throw new InstallException('The database password saved for this setup could not be read. Go back to the database step and enter it again.');
            }
        }

        return [
            'driver' => $database['driver'],
            'host' => $database['host'],
            'port' => $database['port'],
            'database' => $database['database'],
            'username' => $database['username'],
            'password' => $password,
        ];
    }
}
