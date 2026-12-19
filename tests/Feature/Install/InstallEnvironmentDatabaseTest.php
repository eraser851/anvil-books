<?php

namespace Tests\Feature\Install;

use Anvil\Platform\Install\SetupDatabase;
use Anvil\Platform\Install\Wizard;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use App\Models\User;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Setup when the environment names the database, as the desktop app and a
 * developer's .env file do: the database step only says which database it is,
 * and finishing makes the tables and the owner in it.
 *
 * Runs on whichever engine ANVIL_TEST_DB selects, against the real database
 * preparation.
 */
class InstallEnvironmentDatabaseTest extends TestCase
{
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    protected function setUp(): void
    {
        parent::setUp();

        config(['anvil.database_from_environment' => true]);
        $this->app->forgetInstance(SetupDatabase::class);
    }

    public function test_the_database_step_names_the_database_and_asks_nothing(): void
    {
        $label = Wizard::environmentDatabaseLabel();
        $this->assertSame(match ($this->engine()) {
            'mysql' => 'MySQL',
            'mariadb' => 'MariaDB',
            default => 'SQLite',
        }, $label);

        $this->get(route('install.database'))
            ->assertOk()
            ->assertSee('Already chosen: '.$label)
            ->assertDontSee('name="driver"', false)
            ->assertDontSee('Test connection');
    }

    public function test_continuing_stores_no_database_answers_even_if_some_are_posted(): void
    {
        $this->post(route('install.database.store'), $this->serverAnswers())->assertRedirect(route('install.owner'));

        $this->assertSame(['chosen_by' => 'environment'], session('install.steps.database'));
        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, json_encode(app('session.store')->all()));
    }

    public function test_the_connection_test_does_nothing(): void
    {
        $this->post(route('install.database.test'), $this->serverAnswers())->assertRedirect(route('install.database'));

        $this->assertNull(session('connection'));
        $this->assertNull(session('install.drafts.database'));
    }

    public function test_finishing_makes_the_owner_in_that_database_and_saves_no_database_settings(): void
    {
        $this->completeEverySetupStep();

        $this->get(route('install.done'))
            ->assertOk()
            ->assertSee(Wizard::environmentDatabaseLabel().', as named by this installation')
            ->assertDontSee('Password: saved');

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $settings = app(SettingsStore::class)->read();
        $this->assertSame(['business', 'timezone', 'currency', 'fiscal_year_start_month', 'chart_of_accounts'], array_keys($settings));
        $this->assertNull(app(SettingsStore::class)->database());

        $this->assertTrue(app(InstallState::class)->isInstalled());
        $this->assertSame(1, User::query()->count());
        $this->assertSame('pat@example.test', User::query()->firstOrFail()->email);

        // The owner can sign in.
        $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => self::OWNER_PASSWORD])
            ->assertRedirect(route('home'));
        $this->assertAuthenticated();
    }
}
