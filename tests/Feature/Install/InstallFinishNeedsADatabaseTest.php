<?php

namespace Tests\Feature\Install;

use Anvil\Platform\InstallState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Finishing setup makes the application's tables and then the owner, so the
 * database has to be reachable. An empty one is fine: setup runs the
 * migrations. One that cannot be reached is explained in plain language, and
 * nothing changes.
 *
 * Both tests use a SQLite database in memory (or one that cannot be opened), whatever
 * engine ANVIL_TEST_DB selects, so no database server is touched.
 */
class InstallFinishNeedsADatabaseTest extends TestCase
{
    use StartsUninstalled;
    use WalksTheSetupWizard;

    public function test_a_database_without_tables_gets_them_when_setup_finishes(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        $this->assertFalse(Schema::hasTable('users'));

        $this->completeEverySetupStep();

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('anvil_schema_fingerprint'));
        $this->assertSame(1, DB::table('users')->count());
        $this->assertTrue(app(InstallState::class)->isInstalled());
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
