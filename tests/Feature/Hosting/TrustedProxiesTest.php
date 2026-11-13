<?php

namespace Tests\Feature\Hosting;

use Anvil\Platform\Support\TrustedProxies;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\TestCase;

/**
 * ANVIL_TRUSTED_PROXIES names the reverse proxies in front of the app (by
 * address or address range). Only a request that comes from one of them may
 * say, in a header, which address it was really sent from. That address is
 * what the sign-in limit and the other limits count by; without the setting,
 * everyone behind the proxy would share one count, and with a careless setting
 * anyone could claim any address and never be limited.
 */
class TrustedProxiesTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;

    protected function setUp(): void
    {
        parent::setUp();

        // An address that answers with the network address the app believes the request came from.
        Route::get('/_test/address', static fn () => response((string) request()->ip()));
    }

    private function addressSeen(string $from, ?string $forwardedFor): string
    {
        $server = ['REMOTE_ADDR' => $from];

        if ($forwardedFor !== null) {
            $server['HTTP_X_FORWARDED_FOR'] = $forwardedFor;
        }

        return (string) $this->withServerVariables($server)->get('/_test/address')->getContent();
    }

    private function trust(?string $setting): void
    {
        config(['anvil.trusted_proxies' => $setting, 'trustedproxy.proxies' => null]);

        TrustedProxies::apply();
    }

    public function test_with_nothing_set_a_header_changes_nothing(): void
    {
        $this->trust(null);

        $this->assertNull(config('trustedproxy.proxies'));
        $this->assertSame('172.18.0.1', $this->addressSeen('172.18.0.1', '203.0.113.7'));
    }

    public function test_a_named_proxy_is_believed_about_where_the_request_came_from(): void
    {
        $this->trust('172.18.0.1');

        $this->assertSame('203.0.113.7', $this->addressSeen('172.18.0.1', '203.0.113.7'));
    }

    public function test_anyone_else_who_sends_the_header_is_not_believed(): void
    {
        $this->trust('172.18.0.1');

        $this->assertSame('198.51.100.20', $this->addressSeen('198.51.100.20', '203.0.113.7'));
        $this->assertSame('172.18.0.2', $this->addressSeen('172.18.0.2', '203.0.113.7'));
    }

    public function test_a_range_and_several_entries_can_be_named(): void
    {
        $this->trust('10.0.0.5, 172.16.0.0/12 fd00::/8');

        $this->assertSame(['10.0.0.5', '172.16.0.0/12', 'fd00::/8'], config('trustedproxy.proxies'));
        $this->assertSame('203.0.113.7', $this->addressSeen('172.18.0.1', '203.0.113.7'));
        $this->assertSame('203.0.113.7', $this->addressSeen('10.0.0.5', '203.0.113.7'));
        $this->assertSame('10.0.0.6', $this->addressSeen('10.0.0.6', '203.0.113.7'));
    }

    public function test_trust_everyone_is_not_a_setting(): void
    {
        // "*" would let anyone claim any address, and so never be limited. It is left out, like any other mistake.
        foreach (['*', '**', '0.0.0.0/0', '::/0', 'proxy.example.test', '10.0.0.0/99', '<script>'] as $setting) {
            $this->assertSame([], TrustedProxies::parse($setting), $setting);
        }

        $this->trust('*, 10.0.0.5');

        $this->assertSame(['10.0.0.5'], config('trustedproxy.proxies'));
        $this->assertSame('198.51.100.20', $this->addressSeen('198.51.100.20', '203.0.113.7'));
    }

    public function test_what_an_application_set_for_itself_is_left_alone(): void
    {
        config(['anvil.trusted_proxies' => '10.0.0.5', 'trustedproxy.proxies' => ['192.0.2.1']]);

        TrustedProxies::apply();

        $this->assertSame(['192.0.2.1'], config('trustedproxy.proxies'));
    }

    public function test_the_sign_in_limit_counts_by_the_real_address_behind_a_named_proxy(): void
    {
        $this->trust('172.18.0.1');

        $from = static fn (string $address): array => ['REMOTE_ADDR' => '172.18.0.1', 'HTTP_X_FORWARDED_FOR' => $address];

        // One address uses up its twenty tries a minute.
        for ($i = 0; $i < 20; $i++) {
            $this->withServerVariables($from('203.0.113.7'))->post('/login', ['email' => 'nobody'.$i.'@example.test', 'password' => 'wrong'])->assertRedirect();
        }

        $this->withServerVariables($from('203.0.113.7'))->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertStatus(429);

        // Someone else behind the same proxy is not held up by it.
        $this->withServerVariables($from('203.0.113.99'))->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertRedirect();
    }

    public function test_without_the_setting_everyone_behind_the_proxy_shares_one_count(): void
    {
        // What the setting is for: this is how it goes when it is not set.
        $this->trust(null);

        $from = static fn (string $address): array => ['REMOTE_ADDR' => '172.18.0.1', 'HTTP_X_FORWARDED_FOR' => $address];

        for ($i = 0; $i < 20; $i++) {
            $this->withServerVariables($from('203.0.113.7'))->post('/login', ['email' => 'nobody'.$i.'@example.test', 'password' => 'wrong'])->assertRedirect();
        }

        $this->withServerVariables($from('203.0.113.99'))->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertStatus(429);
    }
}
