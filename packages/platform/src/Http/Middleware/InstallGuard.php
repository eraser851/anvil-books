<?php

namespace Anvil\Platform\Http\Middleware;

use Anvil\Platform\InstallState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the site on the right side of first-run setup. It runs first in the
 * "web" group, before cookies and sessions are touched.
 *
 *  - Not installed: every web request except the setup pages, the built
 *    assets, the product's icons and web manifest, and the theme stylesheets
 *    (the visitor's Custom theme, the look for everyone, Follow Omarchy) goes to
 *    the start of setup. (The health check at /up is not in the web group, so it
 *    is always reachable.)
 *  - Installed: the setup pages go to the sign-in page, so setup cannot be
 *    run a second time.
 *
 * Before setup there may be no database tables, so sessions cannot live in
 * the database yet. While not installed, a "database" session driver is
 * swapped for the "file" driver. After setup the configured driver applies again.
 *
 * Also while not installed:
 *
 *  - the debug error page is off, whatever APP_DEBUG says, so an error during
 *    setup can never show what was typed;
 *  - if there is no application key (no APP_KEY, and none could be made in the
 *    data folder), a plain page explains that, instead of the error every page
 *    would otherwise end in.
 */
final class InstallGuard
{
    /** Addresses that work before setup has finished, besides /install and everything under it. */
    public const OPEN_BEFORE_SETUP = [
        'up',
        'build/*',
        'favicon.ico',
        'manifest.webmanifest',
        'icons/*',
        'appearance/custom.css',
        'appearance/everyone.css',
        'appearance/omarchy.css',
        'appearance/omarchy.json',
    ];

    public function __construct(private readonly InstallState $state) {}

    public function handle(Request $request, Closure $next): Response
    {
        $isSetupPage = $request->is('install', 'install/*');

        if ($this->state->isInstalled()) {
            return $isSetupPage ? redirect()->route('login') : $next($request);
        }

        $this->keepSessionsOutOfTheDatabase();
        config(['app.debug' => false]);

        if ($request->is(...self::OPEN_BEFORE_SETUP)) {
            return $next($request);
        }

        if ((string) config('app.key') === '') {
            return response()->view('anvil-platform::install.no-key', [], 503);
        }

        if ($isSetupPage) {
            return $next($request);
        }

        return redirect()->route('install.welcome');
    }

    private function keepSessionsOutOfTheDatabase(): void
    {
        if (config('session.driver') === 'database') {
            config(['session.driver' => 'file']);
        }
    }
}
