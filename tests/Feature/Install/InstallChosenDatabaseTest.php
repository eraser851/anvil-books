<?php

namespace Tests\Feature\Install;

use Anvil\Platform\Install\SetupDatabase;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\Support\LiveConfiguration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Setup when the environment names no database, as on web hosting: the
 * database chosen in the wizard is made ready (the SQLite file created, the
 * migrations run), the owner is made in it, and from then on the application
 * uses it.
 *
 * These tests use the real database preparation. The SQLite ones run on every
 * engine, in a file in the test's data folder. The server one runs only when
 * ANVIL_TEST_DB is mysql or mariadb, against that test server.
 */
class InstallChosenDatabaseTest extends TestCase
{
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->forgetInstance(SetupDatabase::class);
    }

    private function sqliteFile(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'books.sqlite';
    }

    public function test_a_chosen_sqlite_file_is_created_migrated_and_used_from_then_on(): void
    {
        $this->assertFileDoesNotExist($this->sqliteFile());

        $this->completeEverySetupStep();
        $this->post(route('install.finish'))->assertRedirect(route('login'));

        // The file exists, has the tables, and holds the owner.
        $this->assertFileExists($this->sqliteFile());
        $this->assertTrue(Schema::connection(SetupDatabase::CONNECTION)->hasTable('users'));
        $this->assertTrue(Schema::connection(SetupDatabase::CONNECTION)->hasTable('anvil_schema_fingerprint'));
        $this->assertSame(1, DB::connection(SetupDatabase::CONNECTION)->table('users')->count());
        $this->assertSame(1, DB::connection(SetupDatabase::CONNECTION)->table('anvil_schema_fingerprint')->count());

        $this->assertSame(['driver' => 'sqlite', 'file' => 'books.sqlite'], app(SettingsStore::class)->database());
        $this->assertTrue(app(InstallState::class)->isInstalled());

        // The next request reads settings.json and connects to the file.
        DB::disconnect(SetupDatabase::CONNECTION);
        LiveConfiguration::useDatabaseFromSettings($this->app);

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame($this->sqliteFile(), DB::connection()->getDatabaseName());
        $this->assertSame('pat@example.test', User::query()->firstOrFail()->email);

        $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => self::OWNER_PASSWORD])
            ->assertRedirect(route('home'));
        $this->get(route('home'))->assertOk()->assertSee('Signed in as </span>Pat Owner', false);

        DB::disconnect('sqlite');
    }

    public function test_finishing_again_after_a_failure_reuses_the_file(): void
    {
        $this->completeEverySetupStep();

        // The settings file cannot be written the first time.
        $settings = $this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json';
        mkdir($settings);

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));
        $this->assertFileExists($this->sqliteFile());
        $this->assertSame(0, DB::connection(SetupDatabase::CONNECTION)->table('users')->count());

        rmdir($settings);

        $this->post(route('install.finish'))->assertRedirect(route('login'));
        $this->assertSame(1, DB::connection(SetupDatabase::CONNECTION)->table('users')->count());

        DB::disconnect(SetupDatabase::CONNECTION);
    }

    public function test_a_sqlite_file_that_already_has_an_owner_is_refused(): void
    {
        $this->completeEverySetupStep();
        $this->post(route('install.finish'))->assertRedirect(route('login'));
        DB::disconnect(SetupDatabase::CONNECTION);

        // Start again on the same file.
        @unlink(app(InstallState::class)->path());
        $this->unlockSetup();
        $this->completeEverySetupStep();

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));
        $this->get(route('install.done'))->assertSee('This database already has a user account.');
        $this->assertSame(1, DB::connection(SetupDatabase::CONNECTION)->table('users')->count());

        DB::disconnect(SetupDatabase::CONNECTION);
    }

    public function test_a_chosen_server_that_cannot_be_reached_is_explained_without_its_details(): void
    {
        $log = $this->captureLog();

        // A port on this computer that was just free: connecting is refused at
        // once, so the test does not wait.
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($listener);
        $port = (string) parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT);
        fclose($listener);

        $this->completeEverySetupStep([...$this->serverAnswers(), 'host' => '127.0.0.1', 'port' => $port]);

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        $page = $this->get(route('install.done'))
            ->assertSee('The database you chose could not be reached.')
            ->getContent();

        $this->assertStringNotContainsString('SQLSTATE', $page);
        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $page);
        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $log());
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    public function test_a_chosen_mysql_or_mariadb_server_is_migrated_and_used(): void
    {
        $this->requireMysqlFamily();

        $this->completeEverySetupStep([
            'driver' => $this->engine(),
            'host' => (string) getenv('DB_HOST'),
            'port' => (string) (getenv('DB_PORT') ?: '3306'),
            'database' => (string) getenv('DB_DATABASE'),
            'username' => (string) getenv('DB_USERNAME'),
            'password' => (string) getenv('DB_PASSWORD'),
        ]);

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $this->assertSame($this->engine(), app(SettingsStore::class)->database()['driver']);
        $this->assertSame(1, DB::connection(SetupDatabase::CONNECTION)->table('users')->count());

        DB::disconnect(SetupDatabase::CONNECTION);
        LiveConfiguration::useDatabaseFromSettings($this->app);

        $this->assertSame($this->engine(), config('database.default'));
        $this->assertSame('pat@example.test', User::query()->firstOrFail()->email);
    }
}
