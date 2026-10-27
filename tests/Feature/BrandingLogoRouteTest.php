<?php

namespace Tests\Feature;

use Anvil\Platform\Branding;
use Anvil\Platform\InstallState;
use Tests\Concerns\StartsSignedOut;
use Tests\Support\MakesImages;
use Tests\TestCase;

/**
 * /branding/logo: the uploaded logo as an image. It needs no sign-in (the
 * sign-in page shows it) but only works once setup has finished.
 */
class BrandingLogoRouteTest extends TestCase
{
    use MakesImages;
    use StartsSignedOut;

    private function branding(): Branding
    {
        return app(Branding::class);
    }

    private function storeLogo(): string
    {
        $png = $this->pngImage(96, 48);
        $this->branding()->saveLogo($png);

        return $png;
    }

    public function test_the_address_is_branding_logo(): void
    {
        $this->assertSame('/branding/logo', route('branding.logo', absolute: false));
    }

    public function test_it_serves_the_stored_file_as_a_png_with_nosniff(): void
    {
        $png = $this->storeLogo();

        $response = $this->get('/branding/logo')->assertOk();

        $this->assertSame($png, $response->getContent());
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_it_works_for_someone_who_is_signed_out(): void
    {
        $png = $this->storeLogo();

        $this->assertGuest();
        $this->get('/branding/logo')->assertOk();
        $this->assertSame($png, $this->get('/branding/logo')->getContent());
    }

    public function test_it_works_for_someone_who_is_signed_in_too(): void
    {
        $this->storeLogo();
        $this->actingAs($this->signedInUser());

        $this->get('/branding/logo')->assertOk();
    }

    public function test_it_is_a_404_when_there_is_no_logo(): void
    {
        $this->get('/branding/logo')->assertNotFound();
    }

    public function test_a_file_that_is_not_a_png_is_not_served_as_one(): void
    {
        mkdir(dirname($this->branding()->logoPath()), 0700, true);

        foreach (['<html><script>alert(1)</script></html>', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', $this->jpegImage()] as $other) {
            file_put_contents($this->branding()->logoPath(), $other);

            $this->get('/branding/logo')->assertNotFound();
        }
    }

    public function test_before_setup_has_finished_it_goes_to_setup_even_when_a_file_is_there(): void
    {
        $this->storeLogo();
        unlink((new InstallState)->path());

        $this->assertFalse((new InstallState)->isInstalled());
        $this->get('/branding/logo')->assertRedirect(route('install.welcome'));
    }

    public function test_it_carries_a_validator_and_answers_not_modified(): void
    {
        $png = $this->storeLogo();

        $first = $this->get('/branding/logo')->assertOk();
        $etag = $first->headers->get('ETag');

        $this->assertSame('"'.Branding::versionOf($png).'"', $etag);
        $this->assertNotNull($first->headers->get('Last-Modified'));

        $again = $this->get('/branding/logo', ['If-None-Match' => $etag]);

        $again->assertStatus(304);
        $this->assertSame('', $again->getContent());
        $again->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_changed_logo_has_a_new_validator(): void
    {
        $this->storeLogo();
        $old = $this->get('/branding/logo')->headers->get('ETag');

        $this->branding()->saveLogo($this->pngImage(40, 40, transparent: true));

        $new = $this->get('/branding/logo', ['If-None-Match' => $old]);

        $new->assertOk();
        $this->assertNotSame($old, $new->headers->get('ETag'));
    }

    public function test_an_address_that_names_this_logo_can_be_kept_for_a_year(): void
    {
        $this->storeLogo();

        $cache = (string) $this->get('/branding/logo?v='.$this->branding()->logoVersion())->headers->get('Cache-Control');

        $this->assertStringContainsString('max-age=31536000', $cache);
        $this->assertStringContainsString('immutable', $cache);
        $this->assertStringContainsString('private', $cache);
    }

    public function test_any_other_address_is_checked_again_each_time(): void
    {
        $this->storeLogo();

        foreach (['/branding/logo', '/branding/logo?v=', '/branding/logo?v=0123456789ab', '/branding/logo?v[]=x'] as $address) {
            $cache = (string) $this->get($address)->assertOk()->headers->get('Cache-Control');

            $this->assertStringContainsString('no-cache', $cache, $address);
            $this->assertStringNotContainsString('immutable', $cache, $address);
            $this->assertStringNotContainsString('max-age', $cache, $address);
        }
    }

    public function test_fetching_the_logo_starts_no_session_and_sets_no_cookie(): void
    {
        $this->storeLogo();

        $response = $this->get('/branding/logo')->assertOk();

        $response->assertHeaderMissing('Set-Cookie');
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_it_carries_the_security_headers_like_every_other_response(): void
    {
        $this->storeLogo();

        $this->get('/branding/logo')
            ->assertHeader('Content-Security-Policy')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_only_reading_is_allowed(): void
    {
        $this->storeLogo();

        // There is no route for these methods, so they get the usual "not found", and the logo stays.
        $this->post('/branding/logo')->assertNotFound();
        $this->delete('/branding/logo')->assertNotFound();
        $this->assertTrue($this->branding()->hasLogo());
    }

    public function test_the_sign_in_page_shows_the_uploaded_logo(): void
    {
        $this->storeLogo();

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<img src="'.route('branding.logo', ['v' => $this->branding()->logoVersion()], absolute: false).'" alt="">', $html);
    }

    public function test_the_sign_in_page_has_no_logo_image_when_there_is_none(): void
    {
        // The product's own tiled icon is there; no logo is.
        $this->get('/login')->assertOk()->assertDontSee('/branding/logo', false)->assertSee('class="brand-tile"', false);
    }
}
