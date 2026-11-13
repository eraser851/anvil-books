<?php

namespace Tests\Feature\Hosting;

use Anvil\Platform\Http\Middleware\ServeNamedHosts;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ANVIL_HOST names the host names this install answers to. A request that
 * asks for any other name is refused before the app does anything with it, so
 * a made-up name can never end up in a link, a redirect or a cache.
 *
 * With nothing set, nothing changes: every name is answered, as before. This
 * computer's own names (127.0.0.1, localhost, [::1]) are always answered, so
 * the health check and the desktop app keep working whatever is set.
 */
class ServedHostsTest extends TestCase
{
    public function test_with_nothing_set_every_name_is_answered(): void
    {
        config(['anvil.hosts' => null]);

        $this->get('http://anything.example.test/login')->assertRedirect();
        $this->get('http://anything.example.test/up')->assertOk();
    }

    public function test_a_name_that_is_not_listed_is_refused_before_anything_else(): void
    {
        config(['anvil.hosts' => 'books.example.test']);

        $response = $this->get('http://wrong.example.test/');

        $response->assertStatus(421);
        $this->assertStringContainsString('not served under this name', (string) $response->getContent());
        $this->assertStringNotContainsString('wrong.example.test', (string) $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));

        // No redirect that repeats the name, no session, and the usual headers.
        $this->assertNull($response->headers->get('Location'));
        $this->assertSame([], $response->headers->getCookies());
        $this->assertNotNull($response->headers->get('Content-Security-Policy'));
    }

    /** @return array<string, array{string}> */
    public static function everyKindOfAddress(): array
    {
        return [
            'the health check' => ['/up'],
            'the sign-in page' => ['/login'],
            'a settings page' => ['/settings/backups'],
            'an address that does not exist' => ['/no-such-page'],
            'an icon' => ['/favicon.ico'],
        ];
    }

    #[DataProvider('everyKindOfAddress')]
    public function test_every_address_refuses_a_wrong_name(string $address): void
    {
        config(['anvil.hosts' => 'books.example.test']);

        $this->get('http://wrong.example.test'.$address)->assertStatus(421);
        $this->post('http://wrong.example.test'.$address)->assertStatus(421);
    }

    public function test_the_listed_names_are_answered_whatever_the_port_or_the_letter_case(): void
    {
        config(['anvil.hosts' => 'books.example.test, Office-PC  192.0.2.10']);

        foreach (['http://books.example.test/up', 'http://BOOKS.example.test:8443/up', 'http://office-pc/up', 'http://192.0.2.10:48231/up'] as $address) {
            $this->get($address)->assertOk();
        }

        $this->get('http://books.example.test.evil.test/up')->assertStatus(421);
        $this->get('http://evil-books.example.test/up')->assertStatus(421);
    }

    public function test_this_computers_own_names_are_always_answered(): void
    {
        config(['anvil.hosts' => 'books.example.test']);

        foreach (['http://127.0.0.1:48231/up', 'http://localhost/up', 'http://[::1]:48231/up'] as $address) {
            $this->get($address)->assertOk();
        }
    }

    public function test_a_setting_with_nothing_usable_in_it_refuses_every_other_name(): void
    {
        // A mistake in the setting must not quietly open the app to every name.
        config(['anvil.hosts' => ' , * ; <script> ']);

        $this->get('http://books.example.test/up')->assertStatus(421);
        $this->get('http://localhost/up')->assertOk();
    }

    public function test_the_names_are_read_from_the_setting(): void
    {
        $this->assertSame(['books.example.test', 'office-pc', '192.0.2.10'], ServeNamedHosts::names('books.example.test, Office-PC  192.0.2.10'));
        $this->assertSame([], ServeNamedHosts::names('*.example.test http://x/ a_b'));
        $this->assertNull(ServeNamedHosts::names(null));
        $this->assertNull(ServeNamedHosts::names('   '));
    }
}
