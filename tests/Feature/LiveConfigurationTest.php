<?php

namespace Tests\Feature;

use Anvil\Platform\AppKey;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\Support\LiveConfiguration;
use Tests\TestCase;

/**
 * Settings read from the data folder: the application key, the database that
 * setup chose, and where rate limits are counted before setup.
 */
class LiveConfigurationTest extends TestCase
{
    public function test_a_set_app_key_is_left_alone_and_no_file_is_made(): void
    {
        $key = (string) config('app.key');

        LiveConfiguration::useAppKeyFromDataFolder(create: true);

        $this->assertSame($key, config('app.key'));
        $this->assertFalse((new AppKey)->exists());
    }

    public function test_without_app_key_a_web_request_makes_one_in_the_data_folder(): void
    {
        config(['app.key' => '']);

        LiveConfiguration::useAppKeyFromDataFolder(create: true);

        $key = (string) config('app.key');
        $this->assertMatchesRegularExpression(AppKey::PATTERN, $key);
        $this->assertSame($key, (new AppKey)->read());

        // The next request reads the same key back.
        config(['app.key' => '']);
        LiveConfiguration::useAppKeyFromDataFolder(create: true);
        $this->assertSame($key, config('app.key'));
    }

    public function test_without_app_key_a_command_only_reads_the_file(): void
    {
        config(['app.key' => '']);

        LiveConfiguration::useAppKeyFromDataFolder(create: false);
        $this->assertSame('', config('app.key'));
        $this->assertFalse((new AppKey)->exists());

        $key = AppKey::generate();
        file_put_contents((new AppKey)->path(), $key);

        LiveConfiguration::useAppKeyFromDataFolder(create: false);
        $this->assertSame($key, config('app.key'));
    }

    public function test_a_damaged_key_file_leaves_the_key_empty(): void
    {
        config(['app.key' => '']);
        file_put_contents((new AppKey)->path(), 'damaged');

        LiveConfiguration::useAppKeyFromDataFolder(create: true);

        $this->assertSame('', config('app.key'));
        $this->assertSame('damaged', file_get_contents((new AppKey)->path()));
    }

    public function test_the_database_named_by_the_environment_wins(): void
    {
        config(['anvil.database_from_environment' => true]);
        (new SettingsStore)->write(['database' => ['driver' => 'sqlite', 'file' => 'chosen.sqlite']]);
        $before = config('database.default');

        LiveConfiguration::useDatabaseFromSettings($this->app);

        $this->assertSame($before, config('database.default'));
    }

    public function test_a_sqlite_file_chosen_in_setup_becomes_the_default_connection(): void
    {
        config(['anvil.database_from_environment' => false]);
        (new SettingsStore)->write(['database' => ['driver' => 'sqlite', 'file' => 'chosen.sqlite']]);

        LiveConfiguration::useDatabaseFromSettings($this->app);

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'chosen.sqlite', config('database.connections.sqlite.database'));
        $this->assertNull(config('database.connections.sqlite.url'));
        $this->assertTrue(config('database.connections.sqlite.foreign_key_constraints'));
    }

    public function test_a_server_chosen_in_setup_becomes_the_default_connection_with_the_framework_options(): void
    {
        config(['anvil.database_from_environment' => false, 'database.connections.mariadb.url' => 'mysql://elsewhere/db']);
        (new SettingsStore)->write(['database' => [
            'driver' => 'mariadb',
            'host' => 'db.example.test',
            'port' => 3307,
            'database' => 'books_db',
            'username' => 'books_user',
            'password' => 'not-a-real-password',
        ]]);

        LiveConfiguration::useDatabaseFromSettings($this->app);

        $connection = config('database.connections.mariadb');
        $this->assertSame('mariadb', config('database.default'));
        $this->assertSame('mariadb', $connection['driver']);
        $this->assertSame('db.example.test', $connection['host']);
        $this->assertSame(3307, $connection['port']);
        $this->assertSame('books_db', $connection['database']);
        $this->assertSame('books_user', $connection['username']);
        $this->assertSame('not-a-real-password', $connection['password']);
        $this->assertNull($connection['url']);
        $this->assertSame('', $connection['unix_socket']);
        $this->assertSame('utf8mb4', $connection['charset']);
        $this->assertTrue($connection['strict']);
    }

    public function test_no_settings_or_damaged_settings_change_nothing(): void
    {
        config(['anvil.database_from_environment' => false]);
        $before = config('database.default');

        LiveConfiguration::useDatabaseFromSettings($this->app);
        $this->assertSame($before, config('database.default'));

        file_put_contents((new SettingsStore)->path(), json_encode(['database' => ['driver' => 'oracle']]));
        LiveConfiguration::useDatabaseFromSettings($this->app);
        $this->assertSame($before, config('database.default'));

        file_put_contents((new SettingsStore)->path(), json_encode(['database' => ['driver' => 'sqlite', 'file' => '']]));
        LiveConfiguration::useDatabaseFromSettings($this->app);
        $this->assertSame($before, config('database.default'));
    }

    public function test_before_setup_rate_limits_are_counted_in_files_instead_of_the_database(): void
    {
        @unlink((new InstallState)->path());
        config(['cache.default' => 'database', 'cache.limiter' => null]);

        LiveConfiguration::countRateLimitsInFilesBeforeSetup();

        $this->assertSame('file', config('cache.limiter'));
    }

    public function test_after_setup_rate_limits_use_the_configured_store(): void
    {
        config(['cache.default' => 'database', 'cache.limiter' => null]);

        LiveConfiguration::countRateLimitsInFilesBeforeSetup();

        $this->assertNull(config('cache.limiter'));
    }

    public function test_a_store_other_than_the_database_is_left_alone_before_setup(): void
    {
        @unlink((new InstallState)->path());
        config(['cache.default' => 'array', 'cache.limiter' => null]);

        LiveConfiguration::countRateLimitsInFilesBeforeSetup();

        $this->assertNull(config('cache.limiter'));
    }
}
