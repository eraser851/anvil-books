<?php

namespace Tests\Feature\Install;

use Anvil\Platform\InstallState;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Once setup has finished, the setup wizard is closed and the rest of the site works.
 * (Tests start installed unless they opt out, so this class needs no set-up of its own.)
 */
class InstalledSiteTest extends TestCase
{
    use AssertsStrictMarkup;

    public function test_the_test_case_really_starts_installed(): void
    {
        $this->assertTrue(app(InstallState::class)->isInstalled());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function setupAddresses(): array
    {
        return [
            'welcome' => ['/install'],
            'welcome with a slash' => ['/install/'],
            'database' => ['/install/database'],
            'owner' => ['/install/owner'],
            'business' => ['/install/business'],
            'chart' => ['/install/chart'],
            'review' => ['/install/done'],
            'an address under install that matches nothing' => ['/install/whatever'],
        ];
    }

    #[DataProvider('setupAddresses')]
    public function test_every_setup_page_goes_to_the_sign_in_page(string $address): void
    {
        $this->get($address)->assertRedirect(route('login'));
    }

    #[DataProvider('setupAddresses')]
    public function test_every_setup_form_goes_to_the_sign_in_page_too(string $address): void
    {
        $this->post($address, ['driver' => 'sqlite', 'file' => 'books.sqlite'])->assertRedirect(route('login'));
    }

    public function test_the_sign_in_address_is_login(): void
    {
        $this->assertSame('/login', route('login', absolute: false));
    }

    public function test_the_rest_of_the_site_works_as_before(): void
    {
        $this->get('/')->assertOk()->assertSee('Pre-release scaffold. Nothing here is installable yet.');
        $this->get('/settings/appearance')->assertOk();
        $this->get('/up')->assertOk();
        $this->get('/no/such/page')->assertNotFound();
        $this->post('/no/such/page')->assertNotFound();
    }

    public function test_the_sign_in_page_is_honest_that_signing_in_does_not_exist_yet(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk()
            ->assertSee('Signing in is not available yet')
            ->assertSee('Signing in arrives in a later version.')
            ->assertDontSee('<form', false)
            ->assertDontSee('type="password"', false);
        $this->assertStrictMarkup($response->getContent(), 'sign-in placeholder');
    }

    public function test_the_sign_in_page_carries_the_security_headers(): void
    {
        $this->get(route('login'))
            ->assertHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'")
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_installed_sites_keep_their_configured_session_driver(): void
    {
        config(['session.driver' => 'array']);

        $this->get('/')->assertOk();

        $this->assertSame('array', config('session.driver'));
    }
}
