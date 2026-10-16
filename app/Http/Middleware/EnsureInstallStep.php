<?php

namespace App\Http\Middleware;

use App\Install\Wizard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the setup steps in order. Used as "install.step:owner" on a route: if a
 * step before this one is not finished, the person is sent to the first one
 * that is not. This covers the page and the form that saves it.
 */
final class EnsureInstallStep
{
    public function handle(Request $request, Closure $next, string $step): Response
    {
        $wizard = Wizard::for($request);

        if (! $wizard->canVisit($step)) {
            return redirect()->route(Wizard::route($wizard->firstIncomplete()));
        }

        return $next($request);
    }
}
