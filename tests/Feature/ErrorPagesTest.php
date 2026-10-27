<?php

namespace Tests\Feature;

use Anvil\Ui\CustomTheme;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    use AssertsStrictMarkup;

    private const POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";

    protected function setUp(): void
    {
        parent::setUp();

        // What a visitor sees: the error page, never the debug page.
        config(['app.debug' => false, 'logging.default' => 'null']);
    }

    public function test_a_missing_page_renders_our_404_view_with_the_policy_and_no_inline_code(): void
    {
        $response = $this->get('/there/is/nothing/here');

        $response->assertNotFound();
        $response->assertSee('Page not found');
        $response->assertSee('Error 404');
        $response->assertHeader('Content-Security-Policy', self::POLICY);
        $this->assertStrictMarkup($response->getContent(), '404');
    }

    public function test_the_404_page_follows_the_chosen_theme_and_fonts(): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'volt', 'anvil_theme' => 'dark', 'anvil_font_body' => 'atkinson'])
            ->get('/there/is/nothing/here')
            ->getContent();

        $attributes = $this->htmlAttributes($html);

        $this->assertSame('volt', $attributes['data-palette']);
        $this->assertSame('dark', $attributes['data-theme']);
        $this->assertSame('atkinson', $attributes['data-font-body']);
    }

    public function test_the_404_page_is_not_the_frameworks_page(): void
    {
        $html = $this->get('/there/is/nothing/here')->getContent();

        // The framework's error pages carry a large inline style block and utility classes.
        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('antialiased', $html);
        $this->assertStringContainsString('class="plain-card"', $html);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function statuses(): array
    {
        return [
            '401' => [401, 'Sign in required'],
            '402' => [402, 'Payment required'],
            '403' => [403, 'Not allowed'],
            '404' => [404, 'Page not found'],
            '419' => [419, 'Page expired'],
            '429' => [429, 'Too many requests'],
            '500' => [500, 'Something went wrong'],
            '503' => [503, 'Back soon'],
            'other 4xx' => [405, 'The request could not be completed'],
            'other 4xx again' => [418, 'The request could not be completed'],
            'other 5xx' => [502, 'Something went wrong'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_each_status_renders_its_own_view(int $status, string $title): void
    {
        Route::get("/_test/abort/{$status}", fn () => abort($status));

        $response = $this->get("/_test/abort/{$status}");

        $response->assertStatus($status);
        $response->assertSee($title);
        $response->assertSee('Error '.$status);
        $response->assertHeader('Content-Security-Policy', self::POLICY);
        $this->assertStrictMarkup($response->getContent(), "status {$status}");
    }

    public function test_an_unexpected_exception_renders_the_500_view_without_leaking_details(): void
    {
        Route::get('/_test/boom', function () {
            throw new \RuntimeException('the secret detail');
        });

        $response = $this->get('/_test/boom');

        $response->assertStatus(500);
        $response->assertSee('Something went wrong');
        $response->assertDontSee('the secret detail');
        $response->assertDontSee('RuntimeException');
        $response->assertHeader('Content-Security-Policy', self::POLICY);
        $this->assertStrictMarkup($response->getContent(), '500');
    }

    public function test_an_expired_form_renders_the_419_view(): void
    {
        Route::post('/_test/form', fn () => abort(419));

        $this->post('/_test/form')->assertStatus(419)->assertSee('Page expired');
    }

    public function test_error_pages_for_json_requests_stay_json(): void
    {
        $this->getJson('/there/is/nothing/here')->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_the_maintenance_page_keeps_the_persons_custom_theme_and_its_stylesheet_answers(): void
    {
        // The maintenance page is answered before the cookie middleware runs, so the
        // Custom theme's cookie is still encrypted there (the browser test's baseline
        // found the page in Harbor). It is decrypted the same way the middleware does it.
        $custom = CustomTheme::make('#c2185b', null, 'neutral', 'montserrat', 'soft');
        $this->artisan('down')->assertExitCode(0);

        try {
            $html = $this->withCookie('anvil_custom', $custom->toJson())
                ->withUnencryptedCookies(['anvil_palette' => 'custom', 'anvil_theme' => 'dark'])
                ->get('/')
                ->assertStatus(503)
                ->getContent();

            $this->assertSame('custom', $this->htmlAttributes($html)['data-palette']);
            $this->assertStringContainsString('Back soon', $html);
            $this->assertStringContainsString('class="illustration"', $html);

            $this->withCookie('anvil_custom', $custom->toJson())->get('/appearance/custom.css')->assertOk();
            $this->get('/favicon.ico')->assertOk();
        } finally {
            $this->artisan('up');
        }
    }

    public function test_the_error_pages_link_home_and_say_what_to_do(): void
    {
        $this->get('/there/is/nothing/here')
            ->assertSee('Go to the home page')
            ->assertSee('The page you asked for does not exist, or it has moved.');
    }
}
