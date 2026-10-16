<?php

namespace Tests\Feature;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    public function test_up_answers_ok_as_plain_text_with_the_policy(): void
    {
        $response = $this->get('/up');

        $response->assertOk();
        $this->assertSame('OK', $response->getContent());
        $this->assertSame('text/plain; charset=utf-8', strtolower((string) $response->headers->get('Content-Type')));
        $response->assertHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_the_route_is_named_health_and_stays_at_up(): void
    {
        $this->assertSame('/up', route('health', absolute: false));
        $this->assertTrue(Route::has('health'));
    }

    public function test_up_is_not_the_framework_page_and_loads_nothing_from_other_sites(): void
    {
        $body = (string) $this->get('/up', ['Accept' => 'text/html'])->getContent();

        $this->assertStringNotContainsString('<', $body);
        $this->assertStringNotContainsStringIgnoringCase('bunny', $body);
        $this->assertStringNotContainsStringIgnoringCase('jsdelivr', $body);
    }

    public function test_up_answers_the_same_whatever_the_client_asks_for(): void
    {
        $json = $this->get('/up', ['Accept' => 'application/json']);

        $json->assertOk();
        $this->assertSame('OK', $json->getContent());
    }

    public function test_up_tells_the_framework_it_is_diagnosing_health(): void
    {
        Event::fake([DiagnosingHealth::class]);

        $this->get('/up')->assertOk();

        Event::assertDispatched(DiagnosingHealth::class);
    }

    public function test_a_failing_health_listener_makes_up_fail_without_leaking_details(): void
    {
        config(['app.debug' => false, 'logging.default' => 'null']);

        Event::listen(DiagnosingHealth::class, static function (): void {
            throw new \RuntimeException('database password is hunter2');
        });

        $response = $this->get('/up');

        $response->assertStatus(500);
        $this->assertSame('Unavailable', $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $response->assertHeader('Content-Security-Policy');
    }

    public function test_polling_up_starts_no_session_and_sets_no_cookie(): void
    {
        $response = $this->get('/up');

        $response->assertHeaderMissing('Set-Cookie');
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_up_is_not_cached(): void
    {
        $this->assertStringContainsString('no-store', (string) $this->get('/up')->headers->get('Cache-Control'));
    }

    public function test_up_keeps_answering_while_the_site_is_in_maintenance_mode(): void
    {
        $maintenance = $this->app->maintenanceMode();

        $maintenance->activate(['retry' => 60, 'status' => 503, 'secret' => null, 'template' => null, 'redirect' => null, 'refresh' => null]);

        try {
            $this->get('/up')->assertOk();
            $this->get('/')->assertStatus(503)->assertSee('Back soon')->assertHeader('Content-Security-Policy');
        } finally {
            $maintenance->deactivate();
        }

        $this->get('/')->assertOk();
    }
}
