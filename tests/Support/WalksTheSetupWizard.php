<?php

namespace Tests\Support;

use Anvil\Platform\Install\SetupDatabase;
use Anvil\Platform\SetupCode;
use Illuminate\Support\Facades\Log;

/**
 * Helpers for tests that go through the setup wizard: sample answers for each
 * step, a way to post them, and a way to read the log.
 *
 * Each test starts the way setup starts on web hosting, with the setup code
 * already entered:
 *
 *  - the environment names no database, so the wizard asks for one;
 *  - the database chosen in the wizard is only recorded, and the owner is made
 *    in the test database (see FakeSetupDatabase and $setupDatabase).
 *
 * Tests of the code itself, of a database named by the environment and of the
 * real database preparation live in their own classes.
 *
 * The passwords below are made up for these tests. Tests look for them in
 * pages, sessions, files and logs to prove they are never leaked.
 */
trait WalksTheSetupWizard
{
    /** Records the databases the wizard asked to prepare. */
    protected FakeSetupDatabase $setupDatabase;

    /** Laravel runs this before each test, because of the trait's name. */
    protected function setUpWalksTheSetupWizard(): void
    {
        config(['anvil.database_from_environment' => false]);

        $this->setupDatabase = new FakeSetupDatabase;
        $this->app->instance(SetupDatabase::class, $this->setupDatabase);

        $this->unlockSetup();
    }

    /** Enter the setup code on the welcome page. */
    protected function unlockSetup(): void
    {
        $this->post(route('install.unlock'), ['code' => app(SetupCode::class)->current()])
            ->assertRedirect(route('install.database'));
    }

    protected const OWNER_PASSWORD = 'correct horse battery staple';

    protected const DATABASE_PASSWORD = 'Zx9-database-pass-Qw3';

    /** @return array<string, string> */
    protected function sqliteAnswers(): array
    {
        return ['driver' => 'sqlite', 'file' => 'books.sqlite'];
    }

    /** @return array<string, string> */
    protected function serverAnswers(string $driver = 'mysql'): array
    {
        return [
            'driver' => $driver,
            'host' => 'db.example.test',
            'port' => '3307',
            'database' => 'books_db',
            'username' => 'books_user',
            'password' => self::DATABASE_PASSWORD,
        ];
    }

    /** @return array<string, string> */
    protected function ownerAnswers(): array
    {
        return [
            'name' => 'Pat Owner',
            'email' => 'pat@example.test',
            'password' => self::OWNER_PASSWORD,
            'password_confirmation' => self::OWNER_PASSWORD,
        ];
    }

    /** @return array<string, string> */
    protected function businessAnswers(): array
    {
        return ['name' => 'Test Studio', 'address' => "1 Test Lane\nTestville"];
    }

    /** @return array<string, string> */
    protected function currencyAnswers(): array
    {
        return ['currency' => 'USD'];
    }

    /** @return array<string, string> */
    protected function fiscalYearAnswers(): array
    {
        return ['fiscal_year_start_month' => '1'];
    }

    /** @return array<string, string> */
    protected function chartAnswers(): array
    {
        return ['chart' => 'template'];
    }

    /**
     * Post every step in order. Pass the database answers to use something
     * other than SQLite.
     *
     * @param  array<string, string>|null  $database
     */
    protected function completeEverySetupStep(?array $database = null): void
    {
        $this->post(route('install.database.store'), $database ?? $this->sqliteAnswers())->assertRedirect(route('install.owner'));
        $this->post(route('install.owner.store'), $this->ownerAnswers())->assertRedirect(route('install.business'));
        $this->post(route('install.business.store'), $this->businessAnswers())->assertRedirect(route('install.currency'));
        $this->completeCurrencyAndFiscalYear();
        $this->post(route('install.chart.store'), $this->chartAnswers())->assertRedirect(route('install.done'));
    }

    /** Post Books' currency and fiscal-year steps (the steps between the business and the chart). */
    protected function completeCurrencyAndFiscalYear(): void
    {
        $this->post(route('install.currency.store'), $this->currencyAnswers())->assertRedirect(route('install.fiscal-year'));
        $this->post(route('install.fiscal-year.store'), $this->fiscalYearAnswers())->assertRedirect(route('install.chart'));
    }

    /**
     * Send the application's log to a file in the test's data folder, so a test
     * can read what was logged. Returns a function that reads the file.
     *
     * @return callable(): string
     */
    protected function captureLog(): callable
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'captured.log';

        config([
            'logging.default' => 'captured',
            'logging.channels.captured' => ['driver' => 'single', 'path' => $path, 'level' => 'debug'],
        ]);

        // Proof that the capture works, so an empty log means "nothing was logged".
        Log::info('log capture is working');

        // Let go of the log file when the test ends. On Windows an open file keeps
        // its folder from being removed.
        $this->beforeApplicationDestroyed(static function (): void {
            Log::forgetChannel('captured');
        });

        return static fn (): string => is_file($path) ? (string) file_get_contents($path) : '';
    }
}
