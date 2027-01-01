<?php

namespace Anvil\Platform;

use Anvil\Platform\Http\Middleware\EndOldSessions;
use Anvil\Platform\Http\Middleware\InstallGuard;
use Anvil\Platform\Http\Middleware\LimitRequestSize;
use Anvil\Platform\Http\Middleware\LockWhenIdle;
use Anvil\Platform\Http\Middleware\SecureResponseHeaders;
use Anvil\Platform\Http\Middleware\ServeNamedHosts;
use Anvil\Ui\Appearance;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

/**
 * What an application's bootstrap/app.php hands to the platform: its middleware
 * and its exception handling (see docs/shared-platform.md). They are set where
 * Laravel builds the HTTP kernel, so they apply to every request in the same
 * order as when they were written in bootstrap/app.php itself:
 *
 *     ->withMiddleware(function (Middleware $middleware): void {
 *         Wiring::middleware($middleware);
 *     })
 *     ->withExceptions(function (Exceptions $exceptions): void {
 *         Wiring::exceptions($exceptions);
 *     })
 */
final class Wiring
{
    public static function middleware(Middleware $middleware): void
    {
        // Each prepend() goes in front of the ones before it, so these three run in the
        // order: the security headers, the host names, the size.
        //
        // A request of more than 10 MB is refused, except where a large file is expected.
        $middleware->prepend(LimitRequestSize::class);

        // A request for a host name this install is not served under is refused (ANVIL_HOST).
        $middleware->prepend(ServeNamedHosts::class);

        // First in line, so every response carries the security headers: pages,
        // error pages, the maintenance page, redirects and the two refusals above.
        $middleware->prepend(SecureResponseHeaders::class);

        // First in the web group, before cookies and sessions: until first-run
        // setup has finished, every page goes to /install; afterwards /install
        // goes to the sign-in page.
        $middleware->web(prepend: [InstallGuard::class]);

        // Last in the web group, once the session is started and the forgery check has passed.
        // First, a session signed in with a password that has been changed or reset since ends.
        // Then the app lock (Settings > Security): a request after the minutes without use goes
        // to the lock page, and a form sent then is held, never carried out.
        $middleware->web(append: [EndOldSessions::class, LockWhenIdle::class]);
        // (The setup steps' "install.step" alias is the router's, added by PlatformServiceProvider: an
        // alias set here would be replaced by the application's own $middleware->alias() call.)

        // Signed-out people go to the sign-in page; signed-in people who open it go home.
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('home'));

        // The page script can write these cookies, so the server must read
        // them as plain text. The custom theme cookie stays encrypted.
        $middleware->encryptCookies(except: [
            Appearance::THEME_COOKIE,
            Appearance::PALETTE_COOKIE,
            Appearance::FONT_HEADING_COOKIE,
            Appearance::FONT_BODY_COOKIE,
        ]);

        // The health check keeps answering while the site is in maintenance mode, and so
        // do the icons and the theme stylesheets the maintenance page itself links to.
        $middleware->preventRequestsDuringMaintenance(except: [
            'up',
            'favicon.ico',
            'manifest.webmanifest',
            'icons/*',
            'appearance/custom.css',
            'appearance/everyone.css',
            'appearance/omarchy.css',
            'appearance/omarchy.json',
        ]);

        // A backup passphrase is used exactly as it was typed, like a password: a space at either end is part of it.
        $middleware->trimStrings(except: ['passphrase']);
    }

    public static function exceptions(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // What was typed into a backup passphrase box is never put back into a page or kept in the session
        // when a form is sent back with errors.
        $exceptions->dontFlash(['passphrase']);

        // A backup uploaded on the setup pages that is bigger than PHP's limit for a whole request is refused
        // by Laravel before anything else runs (so before the session starts, and without the route being
        // known): a bare "413" error page. Send the person back to the restore page, which says what
        // happened and names the limit. (The page reads the flag; nothing the visitor sent is put in the address.)
        $exceptions->render(function (PostTooLargeException $exception, Request $request) {
            if ($request->isMethod('POST') && $request->is('install/restore')) {
                return redirect()->route('install.restore', ['too_large' => 1]);
            }

            // The same for an update package on Settings > Updates (the page is for a signed-in owner; the
            // redirect only names the flag, and the page checks who is asking as it always does).
            if ($request->isMethod('POST') && $request->is('settings/updates')) {
                return redirect()->route('updates.show', ['too_large' => 1]);
            }

            return null;
        });
    }
}
