<?php

namespace Anvil\Platform\Support;

/**
 * Which reverse proxies the app believes about where a request came from.
 *
 * When the app sits behind a reverse proxy (a web server that passes requests
 * on to it, usually to add HTTPS), every request reaches the app from the
 * proxy's own address. The limits on signing in and on the setup pages count by
 * network address, so everyone would share one count. The proxy says where each
 * request really came from in a header ("X-Forwarded-For"), but so can anyone
 * else, so the header is believed only from the proxies named here.
 *
 * ANVIL_TRUSTED_PROXIES (config anvil.trusted_proxies) lists them, separated by
 * spaces or commas: single addresses ("172.18.0.1") or ranges ("172.16.0.0/12").
 * It is handed to Laravel's own TrustProxies middleware (config
 * trustedproxy.proxies), which is already in every request's path.
 *
 *  - Nothing set: no header is believed, as before.
 *  - There is no "trust everyone": "*" and the ranges that hold every address
 *    ("0.0.0.0/0", "::/0") are left out, because anyone could then claim any
 *    address and never be limited. Anything that is not an address or a range
 *    is left out too.
 *  - If the application has set trustedproxy.proxies itself, that is left alone.
 */
final class TrustedProxies
{
    /** Read the setting and hand the proxies to Laravel. Called when the application starts. */
    public static function apply(): void
    {
        if (config('trustedproxy.proxies') !== null) {
            return;
        }

        $setting = config('anvil.trusted_proxies');

        if (! is_string($setting) || trim($setting) === '') {
            return;
        }

        $proxies = self::parse($setting);

        if ($proxies !== []) {
            config(['trustedproxy.proxies' => $proxies]);
        }
    }

    /**
     * The addresses and ranges in the setting that can be trusted.
     *
     * @return list<string>
     */
    public static function parse(string $setting): array
    {
        $proxies = [];

        foreach (preg_split('/[\s,]+/', trim($setting)) ?: [] as $entry) {
            if ($entry !== '' && self::isAddressOrRange($entry) && ! in_array($entry, $proxies, true)) {
                $proxies[] = $entry;
            }
        }

        return $proxies;
    }

    private static function isAddressOrRange(string $entry): bool
    {
        $parts = explode('/', $entry);

        if (count($parts) > 2) {
            return false;
        }

        $packed = @inet_pton($parts[0]);

        if ($packed === false) {
            return false;
        }

        if (! isset($parts[1])) {
            return true;
        }

        // A range needs at least one fixed bit: "/0" is every address there is.
        return ctype_digit($parts[1]) && (int) $parts[1] >= 1 && (int) $parts[1] <= strlen($packed) * 8;
    }
}
