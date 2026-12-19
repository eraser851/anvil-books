<?php

namespace Anvil\Platform\Install;

use Anvil\Core\Clock;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\SetupCode;
use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\FileChanges;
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
 *  2. in one database transaction:
 *       - creates the owner in its `users` table (the password is already hashed),
 *         with the application's user model (auth.providers.users.model);
 *       - lets each of the product's steps that does something in the database
 *         when setup finishes do it (see FinishesSetup; in Books, the chart step
 *         starts the chart of accounts);
 *       - writes `settings.json` in the data folder: the chosen database (unless
 *         the environment names one), then what each of the product's setup steps
 *         saves (see SetupSteps; in Books, the business name and address, the
 *         currency, the fiscal year's first month and the chart-of-accounts
 *         choice), and the install's time zone, which the organization step asked
 *         for (UTC when it was not asked);
 *  3. last, once the owner is committed, writes the `install.json` marker, which
 *     makes the site count as installed;
 *  4. deletes the setup code.
 *
 * The marker is written last on purpose: a site that counts as installed always
 * has its owner. If step 2 or 3 fails, everything the step wrote is removed
 * again: the owner (rolled back, or deleted if it was already committed),
 * `settings.json` (put back as it was, or deleted if there was none) and the
 * marker. Setup is still open and can simply be finished again: the migrations
 * that already ran are skipped the next time.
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
            'timezone' => self::timezone($wizard),
        ];

        $users = (string) config('auth.providers.users.model');
        $changes = new FileChanges;
        $ownerKey = null;
        $committed = false;

        try {
            DB::connection($connection)->transaction(function () use ($connection, $users, $owner, $settings, $changes, &$ownerKey): void {
                $ownerKey = $users::on($connection)->create([
                    'name' => $owner['name'],
                    'email' => Str::lower($owner['email']),
                    'password' => $owner['password_hash'],
                ])->getKey();

                self::finishSteps($connection, $settings);

                $changes->remember($this->settings->path());
                $this->settings->write($settings);
            });

            $committed = true;

            // Last, with the owner committed: from here on the site counts as installed.
            $changes->remember($this->state->path());
            $this->state->markInstalled();
        } catch (Throwable $exception) {
            $changes->rollBack();

            if ($committed && $ownerKey !== null) {
                $this->removeOwner($connection, $users, $ownerKey);
            }

            if ($exception instanceof InstallException || $exception instanceof StorageException) {
                throw $exception;
            }

            // The text of a database error can name the host and the user, so it is logged and not shown.
            report($exception);

            throw new InstallException('The owner account could not be saved, so setup did not finish and nothing was kept. Try finishing setup again.');
        }

        $this->code->forget();
    }

    /**
     * The product's steps that do something in the database when setup finishes
     * (FinishesSetup), on the connection setup is finishing on: it is the default
     * connection while they run, and the one before is put back after.
     *
     * @param  array<string, mixed>  $settings  what settings.json will hold
     */
    private static function finishSteps(string $connection, array $settings): void
    {
        $steps = array_filter(SetupSteps::all(), static fn (SetupStep $step): bool => $step instanceof FinishesSetup);

        if ($steps === []) {
            return;
        }

        $default = DB::getDefaultConnection();
        DB::setDefaultConnection($connection);

        try {
            foreach ($steps as $step) {
                $step->finishSetup($settings[$step->settingsKey()] ?? null);
            }
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    /** The time zone chosen on the organization step, or UTC when there is none that PHP knows. */
    private static function timezone(Wizard $wizard): string
    {
        $zone = $wizard->data('business')['timezone'] ?? null;

        return is_string($zone) && Clock::isZone($zone) ? $zone : Clock::DEFAULT_ZONE;
    }

    /**
     * Take back an owner that was committed before a later part of the step
     * failed, so finishing again starts from an empty `users` table. Never throws:
     * it is the clean-up after a failure, and the failure itself is what is reported.
     */
    private function removeOwner(string $connection, string $users, mixed $key): void
    {
        try {
            $users::on($connection)->whereKey($key)->delete();
        } catch (Throwable) {
            // The next try says the database already has an account, which is the truth.
        }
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
