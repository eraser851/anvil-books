<?php

namespace Tests\Feature\Install;

use Anvil\Platform\InstallState;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Finishing setup creates the owner in the `users` table, so the application's
 * own database has to be ready. If it is not, setup says so in plain language
 * and changes nothing.
 *
 * Both tests use a SQLite database in memory (or one that cannot be opened), whatever
 * engine ANVIL_TEST_DB selects, so no database server is touched.
 */
class InstallFinishNeedsADatabaseTest extends TestCase
{
    use StartsUninstalled;
    use WalksTheSetupWizard;

    public function test_a_database_without_tables_is_explained_and_nothing_is_written(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        $this->completeEverySetupStep();

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        $this->get(route('install.done'))
            ->assertSee('Setup could not finish')
            ->assertSee('The application database has no tables yet')
            ->assertSee('php artisan migrate');

        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json');
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    public function test_a_database_that_cannot_be_opened_is_explained_without_the_driver_error(): void
    {
        config([
            'database.default' => 'unopenable',
            'database.connections.unopenable' => [
                'driver' => 'sqlite',
                'database' => $this->dataDirectory().DIRECTORY_SEPARATOR.'no-such-folder'.DIRECTORY_SEPARATOR.'books.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);

        $this->completeEverySetupStep();

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        $page = $this->get(route('install.done'))
            ->assertSee('The database the application uses could not be reached.')
            ->getContent();

        $this->assertStringNotContainsString('no-such-folder', $page);
        $this->assertStringNotContainsString('SQLSTATE', $page);
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }
}
