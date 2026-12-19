<?php

namespace Tests\Feature\Install;

use Anvil\Platform\ConnectionTester;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use App\Ledger\StarterChart;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\FakeConnectionTester;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * The last step: it saves settings.json, creates the owner in `users`, writes
 * the install marker, forgets the wizard's answers and goes to the sign-in page.
 *
 * These tests need the application's own tables (the `users` table), so they
 * run on whichever engine ANVIL_TEST_DB selects.
 */
class InstallCompletionTest extends TestCase
{
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    private function settingsPath(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json';
    }

    /** @return array<string, mixed> */
    private function savedSettings(): array
    {
        return json_decode((string) file_get_contents($this->settingsPath()), true, 16, JSON_THROW_ON_ERROR);
    }

    public function test_finishing_with_sqlite_saves_everything_where_it_belongs(): void
    {
        $log = $this->captureLog();

        $this->completeEverySetupStep();
        $this->get(route('install.done'))->assertOk();

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        // settings.json: exactly the fields the wizard collects, and nothing about the owner.
        $settings = $this->savedSettings();
        $this->assertSame(['database', 'business', 'timezone', 'currency', 'fiscal_year_start_month', 'chart_of_accounts'], array_keys($settings));
        $this->assertSame(['driver' => 'sqlite', 'file' => 'books.sqlite'], $settings['database']);
        $this->assertSame(['name' => 'Test Studio', 'address' => "1 Test Lane\nTestville"], $settings['business']);
        $this->assertSame('template', $settings['chart_of_accounts']);
        $this->assertSame('USD', $settings['currency']);
        $this->assertSame(1, $settings['fiscal_year_start_month']);

        // The chart chosen was started as setup finished: the standard chart.
        $this->assertSame(count(StarterChart::STANDARD), LedgerAccount::query()->count());

        $json = (string) file_get_contents($this->settingsPath());
        $this->assertStringNotContainsString(self::OWNER_PASSWORD, $json);
        $this->assertStringNotContainsString('pat@example.test', $json);
        $this->assertStringNotContainsString('Pat Owner', $json);

        // install.json: when, and for which product.
        $state = app(InstallState::class);
        $this->assertTrue($state->isInstalled());
        $marker = json_decode((string) file_get_contents($state->path()), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['installed_at', 'product'], array_keys($marker));
        $this->assertSame('books', $marker['product']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $marker['installed_at']);

        // No half-written files are left behind.
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.'.*.tmp') ?: []);

        // The owner: exactly one, with a hashed password.
        $this->assertSame(1, User::query()->count());
        $owner = User::query()->firstOrFail();
        $this->assertSame('Pat Owner', $owner->name);
        $this->assertSame('pat@example.test', $owner->email);
        $this->assertNotSame(self::OWNER_PASSWORD, $owner->password);
        $this->assertTrue(Hash::isHashed($owner->password));
        $this->assertTrue(Hash::check(self::OWNER_PASSWORD, $owner->password));

        // The wizard's answers are gone from the session.
        $this->assertNull(session('install'));

        // No password in the log.
        $logged = $log();
        $this->assertStringNotContainsString(self::OWNER_PASSWORD, $logged);
        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $logged);
    }

    public function test_after_finishing_setup_is_closed_and_the_site_is_open(): void
    {
        $this->completeEverySetupStep();
        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $this->get(route('install.welcome'))->assertRedirect(route('login'));
        $this->get(route('install.done'))->assertRedirect(route('login'));
        $this->post(route('install.finish'))->assertRedirect(route('login'));
        $this->get('/')->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertSee('Sign in to '.config('anvil.name'));

        // The owner can sign in with the password chosen in the wizard.
        $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => self::OWNER_PASSWORD])
            ->assertRedirect(route('home'));
        $this->get('/')->assertOk()->assertSee('Signed in as </span>Pat Owner', false)->assertSee('Test Studio');

        $this->assertSame(1, User::query()->count());
    }

    public function test_finishing_with_a_server_database_keeps_the_password_only_in_the_settings_file(): void
    {
        $this->app->instance(ConnectionTester::class, FakeConnectionTester::succeeding());
        $log = $this->captureLog();

        $this->post(route('install.database.test'), $this->serverAnswers('mariadb'));
        $this->completeEverySetupStep([...$this->serverAnswers('mariadb'), 'password' => '']);
        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $settings = $this->savedSettings();
        $this->assertSame([
            'driver' => 'mariadb',
            'host' => 'db.example.test',
            'port' => 3307,
            'database' => 'books_db',
            'username' => 'books_user',
            'password' => self::DATABASE_PASSWORD,
        ], $settings['database']);

        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $log());
        $this->assertStringNotContainsString(self::OWNER_PASSWORD, (string) file_get_contents($this->settingsPath()));
        $this->assertNull(session('install'));
    }

    public function test_a_chart_choice_other_than_the_default_is_saved(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->post(route('install.business.store'), ['name' => 'No Address Ltd']);
        $this->completeCurrencyAndFiscalYear();
        $this->post(route('install.chart.store'), ['chart' => 'import-later']);
        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $settings = $this->savedSettings();
        $this->assertSame('import-later', $settings['chart_of_accounts']);
        $this->assertSame(['name' => 'No Address Ltd', 'address' => null], $settings['business']);

        // A chart to be imported after setup: nothing is started.
        $this->assertSame(0, LedgerAccount::query()->count());
    }

    public function test_the_settings_file_is_private_to_its_owner_where_the_platform_supports_it(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not have Unix file permissions, so mode 0600 cannot be checked here.');
        }

        $this->completeEverySetupStep($this->serverAnswers());
        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->settingsPath())), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms(app(InstallState::class)->path())), -4));
    }

    public function test_the_review_page_shows_the_answers_and_no_password(): void
    {
        $this->completeEverySetupStep($this->serverAnswers());

        $page = $this->get(route('install.done'))
            ->assertOk()
            ->assertSee('Review and finish')
            ->assertSee('MySQL on db.example.test, port 3307, database books_db, user books_user')
            ->assertSee('Password: saved')
            ->assertSee('Pat Owner')
            ->assertSee('pat@example.test')
            ->assertSee('Test Studio')
            ->assertSee('Start from a standard chart')
            ->assertSee('US dollar (USD, $)')
            ->assertSee('Fiscal year starts')
            ->assertDontSee('created in a later version')
            ->assertSee('Finish setup')
            ->getContent();

        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $page);
        $this->assertStringNotContainsString(self::OWNER_PASSWORD, $page);
        $this->assertStringNotContainsString('$2y$', $page);
    }

    public function test_setup_will_not_add_an_owner_to_a_database_that_already_has_a_user(): void
    {
        User::query()->create(['name' => 'Someone', 'email' => 'someone@example.test', 'password' => 'whatever password 1']);

        $this->completeEverySetupStep();

        // The error is checked on the page it appears on. (Asking the session about
        // errors between two requests starts it by hand, which loses the flashed message in a test.)
        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        $this->get(route('install.done'))->assertSee('Setup could not finish')->assertSee('already has a user account');
        $this->assertSame(1, User::query()->count());
        $this->assertFileDoesNotExist($this->settingsPath());
        $this->assertFalse(app(InstallState::class)->isInstalled());
        // The answers are still there, so a retry needs no typing.
        $this->assertNotNull(session('install.steps.owner'));
    }

    public function test_nothing_is_kept_if_the_settings_file_cannot_be_written(): void
    {
        $this->completeEverySetupStep();

        // A folder where settings.json should go: the file can never replace it.
        mkdir($this->settingsPath());

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        // The owner was rolled back, and no marker was written.
        $this->assertSame(0, User::query()->count());
        $this->assertFalse(app(InstallState::class)->isInstalled());

        $this->get(route('install.done'))->assertSee('A file in the data folder could not be replaced.');

        // Fix the folder and try again: it works.
        rmdir($this->settingsPath());
        $this->post(route('install.finish'))->assertRedirect(route('login'));
        $this->assertSame(1, User::query()->count());
        $this->assertTrue(app(InstallState::class)->isInstalled());
    }

    public function test_an_owner_password_that_cannot_be_trusted_is_never_stored_as_typed(): void
    {
        $this->completeEverySetupStep();

        // The session holds only the hash.
        $this->assertStringNotContainsString(self::OWNER_PASSWORD, json_encode(app('session.store')->all()));
        $this->assertTrue(Hash::check(self::OWNER_PASSWORD, session('install.steps.owner.password_hash')));
    }

    public function test_the_stored_settings_can_be_read_back_by_the_settings_store(): void
    {
        $this->completeEverySetupStep();
        $this->post(route('install.finish'));

        $store = app(SettingsStore::class);

        $this->assertTrue($store->exists());
        $this->assertSame('sqlite', $store->read()['database']['driver']);
    }
}
