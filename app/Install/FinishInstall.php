<?php

namespace App\Install;

use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\StorageException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The last step of setup. It does these things, in this order, as one unit:
 *
 *  1. creates the owner in the `users` table (the password is already hashed);
 *  2. writes `settings.json` in the data folder: the database choice, the
 *     business name and address, and the chart-of-accounts choice;
 *  3. writes the `install.json` marker, which is what makes the site count as
 *     installed.
 *
 * If any of the three fails, the owner is not kept and no marker is written, so
 * setup can simply be tried again. Nothing else happens here: no accounting
 * tables are created and no chart of accounts is built. The saved database
 * choice is not applied to the running application either; it still uses the
 * connection from its environment.
 */
final class FinishInstall
{
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly InstallState $state,
    ) {}

    /**
     * @throws InstallException setup cannot finish, with a message to show
     * @throws StorageException a file in the data folder could not be written
     */
    public function __invoke(Wizard $wizard): void
    {
        $database = $wizard->data('database');
        $owner = $wizard->data('owner');
        $business = $wizard->data('business');
        $chart = $wizard->data('chart');

        if ($wizard->firstIncomplete() !== 'done' || $database === null || $owner === null || $business === null || $chart === null) {
            throw new InstallException('Some of the steps are not finished yet.');
        }

        $this->checkUsersTable();

        $settings = [
            'database' => $this->databaseSettings($database),
            'business' => ['name' => $business['name'], 'address' => $business['address'] ?? null],
            'chart_of_accounts' => $chart['choice'],
        ];

        DB::transaction(function () use ($owner, $settings): void {
            User::query()->create([
                'name' => $owner['name'],
                'email' => $owner['email'],
                'password' => $owner['password_hash'],
            ]);

            $this->settings->write($settings);
            $this->state->markInstalled();
        });
    }

    /** The application's own database must be ready, and must not have an owner yet. */
    private function checkUsersTable(): void
    {
        try {
            $hasTable = Schema::hasTable('users');
            $hasUsers = $hasTable && DB::table('users')->exists();
        } catch (Throwable) {
            // The text of a database error can name the host and the user, so it is not shown.
            throw new InstallException('The database the application uses could not be reached. Check its settings in the environment file, then finish setup again.');
        }

        if (! $hasTable) {
            throw new InstallException('The application database has no tables yet, so the owner account cannot be saved. Run "php artisan migrate", then finish setup again.');
        }

        if ($hasUsers) {
            throw new InstallException('The application database already has a user account. Setup will not add a second owner to it. Use an empty database, or remove the account first.');
        }
    }

    /**
     * The database section of settings.json.
     *
     * @param  array<string, mixed>  $database
     * @return array<string, string|int>
     */
    private function databaseSettings(array $database): array
    {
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
