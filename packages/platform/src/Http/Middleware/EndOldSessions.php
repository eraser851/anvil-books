<?php

namespace Anvil\Platform\Http\Middleware;

use Anvil\Platform\Password\SessionTie;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a session that was signed in with a password the person no longer has (see
 * Anvil\Platform\Password\SessionTie), on every request of the "web" group, before the
 * app lock looks at it: a locked session ends too, and what an ended session asks for is
 * neither done nor held. A page goes to the sign-in page; a script's request gets 401.
 *
 * The sign-in page and the page that resets a password answer as for someone who is not
 * signed in.
 */
final class EndOldSessions
{
    private const OPEN = ['login', 'login.store', 'password.reset', 'password.reset.store'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null || ! SessionTie::isBroken($request->session(), $user)) {
            return $next($request);
        }

        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        Log::info('A session ended because the password it was signed in with is no longer the account\'s.', ['event' => 'password.session_ended', 'user' => $user->getAuthIdentifier()]);

        if ($request->routeIs(...self::OPEN)) {
            return $next($request);
        }

        throw new AuthenticationException('Unauthenticated.', ['web'], route('login'));
    }
}
