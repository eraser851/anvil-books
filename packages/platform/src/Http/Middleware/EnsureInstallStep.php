<?php

namespace Anvil\Platform\Http\Middleware;

use Anvil\Platform\Install\Wizard;
use Anvil\Platform\SetupCode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the setup steps closed until the setup code has been entered, and in
 * order after that. Used as "install.step:owner" on a route: without the code
 * the person is sent to the welcome page, and if a step before this one is not
 * finished, to the first one that is not. This covers the page and the form
 * that saves it.
 */
final class EnsureInstallStep
{
    public function __construct(private readonly SetupCode $code) {}

    public function handle(Request $request, Closure $next, string $step): Response
    {
        $wizard = Wizard::for($request);

        if (! $wizard->isUnlocked($this->code)) {
            return redirect()->route('install.welcome');
        }

        if (! $wizard->canVisit($step)) {
            return redirect()->route(Wizard::route($wizard->firstIncomplete()));
        }

        return $next($request);
    }
}
