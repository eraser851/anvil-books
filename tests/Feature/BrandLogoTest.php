<?php

namespace Tests\Feature;

use Anvil\Platform\Branding;
use Anvil\Platform\InstallState;
use DOMXPath;
use Tests\Concerns\ActsAsTheOwner;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MakesImages;
use Tests\TestCase;

/**
 * Which logo the pages show. The uploaded logo wins over the one named by
 * ANVIL_LOGO (config('anvil.logo')); with neither, only the name shows.
 */
class BrandLogoTest extends TestCase
{
    use ActsAsTheOwner;
    use AssertsStrictMarkup;
    use MakesImages;

    private function branding(): Branding
    {
        return app(Branding::class);
    }

    private function uploadedAddress(): string
    {
        return route('branding.logo', ['v' => $this->branding()->logoVersion()], absolute: false);
    }

    /** The src of every logo image inside the element with this class (the product's own icons, class brand-..., are not logos). */
    private function imageSources(string $html, string $class): array
    {
        $document = $this->loadHtml($html);
        $sources = [];

        foreach ((new DOMXPath($document))->query('//*[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]//img[not(starts-with(@class, "brand-"))]/@src') as $source) {
            $sources[] = $source->value;
        }

        return $sources;
    }

    public function test_with_no_logo_anywhere_the_sidebar_shows_the_products_icon_and_the_name(): void
    {
        config(['anvil.logo' => null]);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertSame([], $this->imageSources($html, 'brand'));
        $this->assertStringContainsString('<img class="brand-icon" src="/icons/anvil-books-small.svg" alt="" width="28" height="28">', $html);
        $this->assertStringContainsString('<span>'.config('anvil.name').'</span>', $html);
    }

    public function test_the_uploaded_logo_shows_in_the_sidebar_beside_the_name(): void
    {
        $this->branding()->saveLogo($this->pngImage());

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertSame([$this->uploadedAddress()], $this->imageSources($html, 'brand'));
        $this->assertStringContainsString('<span>'.config('anvil.name').'</span>', $html);
    }

    public function test_the_uploaded_logo_shows_on_the_sign_in_page_and_the_error_pages(): void
    {
        $this->branding()->saveLogo($this->pngImage());
        auth()->logout();

        $this->assertSame([$this->uploadedAddress()], $this->imageSources($this->get('/login')->assertOk()->getContent(), 'brand'));
        $this->assertSame([$this->uploadedAddress()], $this->imageSources($this->get('/no/such/page')->assertNotFound()->getContent(), 'brand'));
    }

    public function test_the_address_is_a_path_on_this_site_and_carries_the_version(): void
    {
        $this->branding()->saveLogo($this->pngImage());

        $this->assertMatchesRegularExpression('~^/branding/logo\?v=[0-9a-f]{12}$~', $this->uploadedAddress());
        $this->assertStringContainsString($this->uploadedAddress(), $this->get('/')->getContent());
    }

    public function test_a_new_logo_gets_a_new_address_so_browsers_do_not_keep_the_old_one(): void
    {
        $this->branding()->saveLogo($this->pngImage(60, 30));
        $first = $this->imageSources($this->get('/')->getContent(), 'brand');

        $this->branding()->saveLogo($this->pngImage(30, 60, transparent: true));
        $second = $this->imageSources($this->get('/')->getContent(), 'brand');

        $this->assertNotSame($first, $second);
    }

    public function test_the_configured_logo_shows_when_nothing_is_uploaded(): void
    {
        config(['anvil.logo' => 'images/studio-logo.svg']);

        $this->assertSame([asset('images/studio-logo.svg')], $this->imageSources($this->get('/')->getContent(), 'brand'));
    }

    public function test_the_uploaded_logo_wins_over_the_configured_one(): void
    {
        config(['anvil.logo' => 'images/studio-logo.svg']);
        $this->branding()->saveLogo($this->pngImage());

        $sources = $this->imageSources($this->get('/')->getContent(), 'brand');

        $this->assertSame([$this->uploadedAddress()], $sources);
    }

    public function test_removing_the_upload_brings_the_configured_logo_back(): void
    {
        config(['anvil.logo' => 'images/studio-logo.svg']);
        $this->branding()->saveLogo($this->pngImage());

        $this->delete('/settings/branding/logo')->assertRedirect(route('branding.edit'));

        $this->assertSame([asset('images/studio-logo.svg')], $this->imageSources($this->get('/')->getContent(), 'brand'));
    }

    public function test_a_configured_logo_that_is_not_a_path_on_this_site_is_ignored(): void
    {
        foreach (['https://cdn.example.test/logo.png', 'http://example.test/logo.png', '//example.test/logo.png', 'data:image/png;base64,AAAA', 'javascript:alert(1)', ''] as $remote) {
            config(['anvil.logo' => $remote]);

            $html = $this->get('/')->assertOk()->getContent();

            $this->assertSame([], $this->imageSources($html, 'brand'), $remote);
            $this->assertStrictMarkup($html, "logo {$remote}");
        }
    }

    public function test_the_configured_logo_shows_on_the_plain_pages_too(): void
    {
        config(['anvil.logo' => 'images/studio-logo.svg']);
        auth()->logout();

        $this->assertSame([asset('images/studio-logo.svg')], $this->imageSources($this->get('/login')->getContent(), 'brand'));
    }

    public function test_a_leftover_upload_is_not_shown_before_setup_has_finished(): void
    {
        $this->branding()->saveLogo($this->pngImage());
        unlink((new InstallState)->path());
        auth()->logout();

        // The logo route sends everyone to setup until it has finished, so the setup pages must not point at it.
        $html = $this->get('/install')->assertOk()->getContent();

        $this->assertStringNotContainsString('/branding/logo', $html);
        $this->assertSame([], $this->imageSources($html, 'brand'));
    }

    public function test_pages_with_the_uploaded_logo_have_no_inline_code(): void
    {
        $this->branding()->saveLogo($this->pngImage());

        foreach (['/', '/settings/appearance', '/settings/branding'] as $address) {
            $this->assertStrictMarkup($this->get($address)->assertOk()->getContent(), $address.' with a logo');
        }

        auth()->logout();
        $this->assertStrictMarkup($this->get('/login')->getContent(), 'sign-in page with a logo');
    }

    public function test_the_content_security_policy_allows_the_logo_without_widening_it(): void
    {
        $this->branding()->saveLogo($this->pngImage());

        // The logo is from this site, so the existing "img-src 'self' data:" covers it.
        $this->get('/')->assertHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    }
}
