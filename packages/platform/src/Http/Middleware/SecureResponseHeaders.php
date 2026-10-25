<?php

namespace Anvil\Platform\Http\Middleware;

use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the security headers every response carries, above all the strict
 * Content Security Policy: scripts, styles, images, fonts and connections
 * may come only from this site. There are no inline scripts or styles and no
 * remote assets, so the policy needs no exceptions.
 *
 * Two things can widen it, and only when asked:
 *
 * - `anvil.payments.form_action` names a hosted payment page that a form may
 *   send people to. It is empty by default.
 * - While the Vite development server is running (its "hot" file exists), that
 *   server's address is allowed for scripts, styles, fonts, images and
 *   connections, including its websocket. This never applies to a built site.
 */
final class SecureResponseHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        // A response that already carries its own policy keeps it.
        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', self::policy());
        }

        return $response;
    }

    /**
     * The Content Security Policy for the current settings.
     */
    public static function policy(): string
    {
        $dev = self::devServer();

        $source = static fn (string $directive, string ...$extra): string => $directive.' '.implode(' ', ["'self'", ...$extra]);

        $directives = [
            "default-src 'self'",
            $source('script-src', ...($dev === null ? [] : [$dev['origin']])),
            $source('style-src', ...($dev === null ? [] : [$dev['origin']])),
            $source('img-src', ...['data:', ...($dev === null ? [] : [$dev['origin']])]),
            $source('font-src', ...($dev === null ? [] : [$dev['origin']])),
            $source('connect-src', ...($dev === null ? [] : [$dev['origin'], $dev['socket']])),
            "frame-ancestors 'none'",
            "base-uri 'self'",
            $source('form-action', ...self::paymentTargets()),
        ];

        return implode('; ', $directives);
    }

    /**
     * The addresses from `anvil.payments.form_action`, with anything that is
     * not a plain https address left out so a bad value cannot change the
     * policy in other ways.
     *
     * @return list<string>
     */
    public static function paymentTargets(): array
    {
        $configured = config('anvil.payments.form_action');

        if (! is_string($configured) || trim($configured) === '') {
            return [];
        }

        $targets = [];

        foreach (preg_split('/[\s,]+/', trim($configured)) ?: [] as $candidate) {
            if (preg_match('~^https://[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:[0-9]{1,5})?$~i', $candidate) === 1) {
                $targets[] = $candidate;
            }
        }

        return array_values(array_unique($targets));
    }

    /**
     * The Vite development server's address, or null if it is not running.
     *
     * @return array{origin: string, socket: string}|null
     */
    private static function devServer(): ?array
    {
        $vite = app(Vite::class);

        if (! $vite->isRunningHot()) {
            return null;
        }

        $address = trim((string) @file_get_contents($vite->hotFile()));

        if (preg_match('~^(https?)://(\[[0-9a-f:]+\]|[a-z0-9.-]+)(:[0-9]{1,5})?/?$~i', $address, $match) !== 1) {
            return null;
        }

        $origin = strtolower($match[1]).'://'.$match[2].($match[3] ?? '');

        return [
            'origin' => $origin,
            'socket' => (strtolower($match[1]) === 'https' ? 'wss' : 'ws').'://'.$match[2].($match[3] ?? ''),
        ];
    }
}
