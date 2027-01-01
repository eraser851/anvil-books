<?php

namespace Anvil\Platform\Http\Middleware;

use Anvil\Platform\Lock\AppLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The app lock on every request of the "web" group (see AppLock).
 *
 *  - Nobody signed in (the setup pages, the sign-in page), or no session (the
 *    icons and stylesheets): nothing to do, never locked.
 *  - The lock's own addresses and signing out: always let through, and not
 *    counted as use (the page script's status question must not keep the app
 *    open). The page that resets a forgotten password is let through too: a locked
 *    app is where a forgotten password is usually noticed. It opens only with a
 *    one-time pass from this computer's menu, and shows nothing of the books (see
 *    Anvil\Platform\Password\ResetPass).
 *  - Locked: nothing the request asks is done. A page goes to the lock page,
 *    which takes the person back to it after the right password. A form is
 *    held, not carried out (the person is asked to send it again after
 *    unlocking: it is never replayed by itself). A script's request gets 423
 *    "Locked" and no page.
 *  - Otherwise: the request counts as use, and goes on.
 */
final class LockWhenIdle
{
    /** Route names that are never locked and never count as use. */
    private const OPEN = ['lock.show', 'lock.unlock', 'lock.now', 'lock.status', 'logout', 'password.reset', 'password.reset.store'];

    public function __construct(private readonly AppLock $lock) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null || $request->routeIs(...self::OPEN)) {
            return $next($request);
        }

        $session = $request->session();

        if (! $this->lock->isLocked($session, $user)) {
            $page = $request->isMethod('GET') && ! $request->ajax() && ! $request->expectsJson() ? $request->getRequestUri() : null;
            $this->lock->touch($session, $user, $page);

            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Locked'], 423);
        }

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            $this->lock->rememberPage($session, $request->getRequestUri());

            return redirect()->route('lock.show');
        }

        $this->lock->holdForm($session, $request->except(array_keys($request->allFiles())));

        return redirect()->route('lock.show', status: 303);
    }
}
