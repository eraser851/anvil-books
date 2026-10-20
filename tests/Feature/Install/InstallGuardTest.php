<?php

namespace Tests\Feature\Install;

use Anvil\Platform\InstallState;
use Anvil\Platform\SetupCode;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StartsUninstalled;
use Tests\TestCase;

/**
 * Before first-run setup has finished, the whole site is the setup wizard.
 */
class InstallGuardTest extends TestCase
{
    use StartsUninstalled;

    private const POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";

    public function test_the_test_case_really_starts_uninstalled(): void
    {
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertFileDoesNotExist(app(InstallState::class)->path());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pagesThatGoToSetup(): array
    {
        return [
            'home' => ['/'],
            'design page' => ['/design'],
            'appearance settings' => ['/settings/appearance'],
            'appearance preview' => ['/settings/appearance/preview'],
            'sign-in page' => ['/login'],
            'an address that matches nothing' => ['/no/such/page'],
            'a deep address that matches nothing' => ['/clients/42/invoices'],
        ];
    }

    #[DataProvider('pagesThatGoToSetup')]
    public function test_every_other_page_goes_to_the_start_of_setup(string $address): void
    {
        $this->get($address)->assertRedirect(route('install.welcome'));
    }

    public function test_the_start_of_setup_is_the_install_address(): void
    {
        $this->assertSame('/install', route('install.welcome', absolute: false));
    }

    public function test_a_form_posted_to_another_page_goes_to_setup_too(): void
    {
        $this->post('/settings/appearance', ['palette' => 'harbor'])->assertRedirect(route('install.welcome'));
        $this->post('/no/such/page')->assertRedirect(route('install.welcome'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function setupPages(): array
    {
        return [
            'welcome' => ['/install'],
            'database' => ['/install/database'],
        ];
    }

    #[DataProvider('setupPages')]
    public function test_the_setup_pages_are_reachable_once_the_code_is_entered(string $address): void
    {
        $this->post(route('install.unlock'), ['code' => app(SetupCode::class)->current()]);

        $this->get($address)->assertOk();
    }

    public function test_without_the_code_only_the_welcome_page_opens(): void
    {
        $this->get('/install')->assertOk();
        $this->get('/install/database')->assertRedirect(route('install.welcome'));
    }

    public function test_the_health_check_is_reachable_before_setup(): void
    {
        $response = $this->get('/up');

        $response->assertOk();
        $this->assertSame('OK', $response->getContent());
    }

    public function test_the_custom_theme_stylesheet_is_not_redirected(): void
    {
        // Without a saved custom theme it is a plain 404, which proves the guard let it through.
        $this->get('/appearance/custom.css')->assertNotFound();
    }

    public function test_built_assets_are_not_redirected(): void
    {
        // Built assets are normally files the web server hands out itself. If one ever
        // reaches the application, setup must not swallow it.
        Route::middleware('web')->get('/build/assets/test-asset.css', fn () => response('body{}', 200, ['Content-Type' => 'text/css']));

        $this->get('/build/assets/test-asset.css')->assertOk();
        $this->get('/build/assets/missing-asset.css')->assertNotFound();
    }

    public function test_a_page_other_than_the_open_ones_is_still_redirected_even_if_it_looks_close(): void
    {
        foreach (['/installer', '/up/again', '/build', '/appearance/custom.css.map', '/settings/install'] as $address) {
            $this->get($address)->assertRedirect(route('install.welcome'));
        }
    }

    public function test_the_redirect_carries_the_security_headers(): void
    {
        $response = $this->get('/');

        $response->assertRedirect(route('install.welcome'));
        $response->assertHeader('Content-Security-Policy', self::POLICY);
        $response->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_setup_pages_do_not_need_the_database_for_their_sessions(): void
    {
        // Before setup there may be no sessions table. A "database" session driver
        // is swapped for "file" while the site is not installed.
        $sessions = $this->dataDirectory().DIRECTORY_SEPARATOR.'sessions';
        mkdir($sessions);

        config(['session.driver' => 'database', 'session.files' => $sessions]);

        $this->get(route('install.welcome'))->assertOk();

        $this->assertSame('file', config('session.driver'));
    }

    public function test_other_session_drivers_are_left_alone(): void
    {
        config(['session.driver' => 'array']);

        $this->get(route('install.welcome'))->assertOk();

        $this->assertSame('array', config('session.driver'));
    }

    public function test_a_marker_from_another_product_does_not_count(): void
    {
        file_put_contents(app(InstallState::class)->path(), json_encode(['installed_at' => '2026-10-16T12:00:00Z', 'product' => 'keep']));

        $this->get('/')->assertRedirect(route('install.welcome'));
    }

    public function test_a_damaged_marker_does_not_count(): void
    {
        file_put_contents(app(InstallState::class)->path(), '{ this is not json');

        $this->get('/')->assertRedirect(route('install.welcome'));
        $this->get('/install')->assertOk();
    }

    public function test_the_welcome_page_says_what_setup_does_and_how_to_start(): void
    {
        $this->get('/install')
            ->assertOk()
            ->assertSee('Welcome to '.config('anvil.name'))
            ->assertSee('Pre-release')
            ->assertSee('Enter the setup code')
            ->assertSee(route('install.unlock'), false)
            ->assertDontSee('Start setup');
    }

    public function test_the_welcome_page_warns_when_the_data_folder_cannot_be_written(): void
    {
        $blocker = $this->dataDirectory().DIRECTORY_SEPARATOR.'a-file';
        file_put_contents($blocker, 'x');

        // A folder that would have to be made inside a file can never be written.
        config(['anvil.data_dir' => $blocker.DIRECTORY_SEPARATOR.'data']);

        $this->get('/install')->assertOk()->assertSee('The data folder cannot be written to');
    }

    public function test_the_welcome_page_does_not_warn_when_the_data_folder_is_fine(): void
    {
        $this->get('/install')->assertOk()->assertDontSee('The data folder cannot be written to');
    }
}
