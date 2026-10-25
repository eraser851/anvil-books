<?php

namespace Tests\Feature;

use Anvil\Platform\Http\Middleware\SecureResponseHeaders;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecureResponseHeadersTest extends TestCase
{
    private const POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function addresses(): array
    {
        return [
            'home' => ['/'],
            'design page' => ['/design'],
            'appearance page' => ['/settings/appearance'],
            'health check' => ['/up'],
            'a page that does not exist' => ['/no/such/page'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_every_response_carries_the_exact_policy_and_the_other_headers(string $address): void
    {
        $response = $this->get($address);

        $response->assertHeader('Content-Security-Policy', self::POLICY);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    }

    public function test_redirects_and_posts_carry_the_headers_too(): void
    {
        $response = $this->post('/settings/appearance', ['palette' => 'nonsense']);

        $response->assertRedirect();
        $response->assertHeader('Content-Security-Policy', self::POLICY);
        $response->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_an_error_page_carries_the_headers(): void
    {
        Route::get('/_test/server-error', fn () => abort(500));

        $this->get('/_test/server-error')
            ->assertStatus(500)
            ->assertHeader('Content-Security-Policy', self::POLICY)
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    }

    public function test_the_policy_names_every_required_directive_and_no_unsafe_source(): void
    {
        $policy = SecureResponseHeaders::policy();

        foreach (['default-src', 'script-src', 'style-src', 'img-src', 'font-src', 'connect-src', 'frame-ancestors', 'base-uri', 'form-action'] as $directive) {
            $this->assertStringContainsString($directive.' ', $policy);
        }

        $this->assertStringNotContainsString('unsafe-inline', $policy);
        $this->assertStringNotContainsString('unsafe-eval', $policy);
        $this->assertStringNotContainsString('http', $policy);
        $this->assertStringNotContainsString('*', $policy);
    }

    public function test_a_policy_set_by_a_controller_is_kept(): void
    {
        Route::get('/_test/own-policy', fn () => response('x')->header('Content-Security-Policy', "default-src 'none'"));

        $this->get('/_test/own-policy')
            ->assertHeader('Content-Security-Policy', "default-src 'none'")
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_the_payment_target_is_not_in_the_policy_by_default(): void
    {
        $this->assertNull(config('anvil.payments.form_action'));

        $this->get('/')->assertHeader('Content-Security-Policy', self::POLICY);
    }

    public function test_the_payment_target_appears_in_form_action_only_when_configured(): void
    {
        config(['anvil.payments.form_action' => 'https://pay.example.test']);

        $this->get('/')->assertHeader(
            'Content-Security-Policy',
            str_replace("form-action 'self'", "form-action 'self' https://pay.example.test", self::POLICY),
        );
    }

    public function test_several_payment_targets_can_be_given(): void
    {
        config(['anvil.payments.form_action' => 'https://pay.example.test https://checkout.example.test:8443, https://pay.example.test']);

        $this->get('/')->assertHeader(
            'Content-Security-Policy',
            str_replace("form-action 'self'", "form-action 'self' https://pay.example.test https://checkout.example.test:8443", self::POLICY),
        );
    }

    public function test_a_payment_target_that_could_change_the_policy_is_ignored(): void
    {
        foreach ([
            "https://pay.example.test; script-src 'unsafe-inline'",
            'http://pay.example.test',
            '*',
            "'unsafe-inline'",
            'https://',
            'javascript:alert(1)',
            '',
            '   ',
        ] as $value) {
            config(['anvil.payments.form_action' => $value]);

            $this->assertSame([], SecureResponseHeaders::paymentTargets(), 'accepted '.json_encode($value));
            $this->get('/')->assertHeader('Content-Security-Policy', self::POLICY);
        }
    }

    public function test_only_whole_https_addresses_are_taken_from_a_value_with_other_text_in_it(): void
    {
        config(['anvil.payments.form_action' => "https://pay.example.test\r\nX-Injected: yes; script-src *"]);

        $this->assertSame(['https://pay.example.test'], SecureResponseHeaders::paymentTargets());
        $this->assertStringNotContainsString("\n", SecureResponseHeaders::policy());
        $this->assertStringNotContainsString("\r", SecureResponseHeaders::policy());
    }

    public function test_the_vite_development_server_is_allowed_only_while_its_hot_file_exists(): void
    {
        $this->withVite();

        // No hot file: a built site. Nothing extra is allowed.
        app(Vite::class)->useHotFile(sys_get_temp_dir().'/anvil-no-such-hot-file');
        $this->assertSame(self::POLICY, SecureResponseHeaders::policy());

        $hot = $this->hotFile('http://localhost:5173');

        app(Vite::class)->useHotFile($hot);

        $this->assertSame(
            "default-src 'self'; script-src 'self' http://localhost:5173; style-src 'self' http://localhost:5173; img-src 'self' data: http://localhost:5173; font-src 'self' http://localhost:5173; connect-src 'self' http://localhost:5173 ws://localhost:5173; frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
            SecureResponseHeaders::policy(),
        );

        $this->get('/')->assertHeader('Content-Security-Policy', SecureResponseHeaders::policy());
    }

    public function test_the_development_server_on_an_ipv6_address_gets_a_matching_websocket(): void
    {
        $this->withVite();

        app(Vite::class)->useHotFile($this->hotFile("http://[::1]:5173\n"));

        $policy = SecureResponseHeaders::policy();

        $this->assertStringContainsString("connect-src 'self' http://[::1]:5173 ws://[::1]:5173;", $policy);
    }

    public function test_an_https_development_server_gets_a_secure_websocket(): void
    {
        $this->withVite();

        app(Vite::class)->useHotFile($this->hotFile('https://dev.example.test:5173'));

        $this->assertStringContainsString("connect-src 'self' https://dev.example.test:5173 wss://dev.example.test:5173;", SecureResponseHeaders::policy());
    }

    public function test_a_hot_file_with_something_else_in_it_is_ignored(): void
    {
        $this->withVite();

        foreach (["http://localhost:5173; script-src 'unsafe-inline'", 'not an address', '', 'javascript:alert(1)'] as $content) {
            app(Vite::class)->useHotFile($this->hotFile($content));

            $this->assertSame(self::POLICY, SecureResponseHeaders::policy(), 'accepted '.json_encode($content));
        }
    }

    private function hotFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'anvil-hot');
        file_put_contents($path, $content);

        $this->temporaryFiles[] = $path;

        return $path;
    }
}
