<?php

namespace Anvil\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * How big a request may be: 10 MB, except at the three addresses that take a
 * large file.
 *
 * The desktop app and the container let PHP accept very large uploads (about
 * 1 GB), because a backup, an export or an update package can be that large.
 * Without this, that allowance held for every address, the sign-in form
 * included, so anyone who could reach the app could make it take in a gigabyte
 * without signing in. Now only these addresses take a large request:
 *
 *  - install/restore   a backup, on the setup pages (after the setup code);
 *  - install/import    an export, on the setup pages (after the setup code);
 *  - settings/updates  an update package (the owner only).
 *
 * Anywhere else, a request that says it is larger than BYTES is refused with
 * "413 Content Too Large", before the session starts or anything is read from
 * it. It is the same error Laravel gives for a request over PHP's own limit
 * (post_max_size), and it is shown the same way.
 *
 * This looks at the size the request declares (its Content-Length), which is
 * what a browser sends. The web server in front is given the same rule so that
 * it stops reading at the limit whatever the request declares: for the
 * container, see build/docker/Caddyfile.template, whose list of addresses a
 * test compares with LARGE_UPLOADS.
 */
final class LimitRequestSize
{
    /** The largest request anywhere but at LARGE_UPLOADS: 10 MB. */
    public const BYTES = 10485760;

    /** The addresses that take a large file (as Request::is() patterns). */
    public const LARGE_UPLOADS = ['install/restore', 'install/import', 'settings/updates'];

    public const MESSAGE = 'The request is larger than 10 MB, which is the most this address takes.';

    public function handle(Request $request, Closure $next): Response
    {
        $declared = (int) $request->server('CONTENT_LENGTH');

        if ($declared > self::BYTES && ! $request->is(...self::LARGE_UPLOADS)) {
            throw new PostTooLargeException(self::MESSAGE);
        }

        return $next($request);
    }
}
