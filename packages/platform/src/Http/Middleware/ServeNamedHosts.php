<?php

namespace Anvil\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers only for the host names this install is meant to be reached by.
 *
 * A browser says which name it asked for (the "Host" of the request), and
 * anyone can send any name. An app that answers to all of them can be made to
 * put a made-up name into a link or a redirect. So the names can be listed in
 * ANVIL_HOST (config anvil.hosts), separated by spaces or commas, for example
 * "books.example.test 192.0.2.10". A request for any other name gets
 * "421 Misdirected Request" and nothing else: no page, no redirect, no session.
 *
 *  - Nothing set: every name is answered, as before. An install on shared
 *    hosting, where the web server already chooses the site by name, needs
 *    nothing here.
 *  - This computer's own names (127.0.0.1, localhost, [::1]) are always
 *    answered, so the health check and the desktop app work whatever is set.
 *  - A name is letters, digits, dots and dashes (or an IPv4 address). Anything
 *    else in the setting is left out; a setting with nothing usable in it means
 *    "this computer's names only", never "every name".
 *
 * The container's web server applies the same list before the request reaches
 * PHP (build/docker/Caddyfile.template), where it is always on.
 */
final class ServeNamedHosts
{
    private const ALWAYS = ['127.0.0.1', 'localhost', '[::1]', '::1'];

    public function handle(Request $request, Closure $next): Response
    {
        $names = self::names(config('anvil.hosts'));

        if ($names === null) {
            return $next($request);
        }

        try {
            $asked = strtolower($request->getHost());
        } catch (SuspiciousOperationException) {
            $asked = '';
        }

        if (in_array($asked, self::ALWAYS, true) || in_array($asked, $names, true)) {
            return $next($request);
        }

        // Plain text, and never the name that was asked for.
        return response(
            'This app is not served under this name. The names it answers to are set in ANVIL_HOST.'."\n",
            421,
            ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store'],
        );
    }

    /**
     * The names in the setting, in lower case, or null when nothing is set.
     *
     * @return list<string>|null
     */
    public static function names(mixed $setting): ?array
    {
        if (! is_string($setting) || trim($setting) === '') {
            return null;
        }

        $names = [];

        foreach (preg_split('/[\s,]+/', strtolower(trim($setting))) ?: [] as $name) {
            if (preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/D', $name) === 1 && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
