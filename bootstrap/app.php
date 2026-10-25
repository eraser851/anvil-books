<?php

use Anvil\Platform\Wiring;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The secure headers on every response, the setup guard, the sign-in
        // redirects, the cookie and trimming exceptions: the shared platform's
        // (see docs/shared-platform.md).
        Wiring::middleware($middleware);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Wiring::exceptions($exceptions);
    })->create();
