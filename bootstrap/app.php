<?php

use Anvil\Ui\Appearance;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureInstallStep;
use App\Http\Middleware\InstallGuard;
use App\Http\Middleware\SecureResponseHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        // The health check at /up is registered here, outside the "web" group,
        // so a poll starts no session and writes nothing. The framework's own
        // health page loads files from other sites, which the Content Security
        // Policy forbids, so it is not used.
        then: function (): void {
            Route::get('/up', HealthController::class)->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First in line, so every response carries the security headers: pages,
        // error pages, the maintenance page and redirects.
        $middleware->prepend(SecureResponseHeaders::class);

        // First in the web group, before cookies and sessions: until first-run
        // setup has finished, every page goes to /install; afterwards /install
        // goes to the sign-in page.
        $middleware->web(prepend: [InstallGuard::class]);
        $middleware->alias(['install.step' => EnsureInstallStep::class]);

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

        // The health check keeps answering while the site is in maintenance mode.
        $middleware->preventRequestsDuringMaintenance(except: ['up']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
