<?php

namespace Anvil\Platform\Password;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;

/**
 * Ties a signed-in session to the password it was signed in with, so that changing or
 * resetting the password ends every other session of that person, whatever the sessions
 * are kept in (the database, files or anything else).
 *
 * Signing in already leaves the tie in the session: Laravel's guard puts a keyed digest
 * (HMAC-SHA-256 with the application key) of the account's password hash there. Here it
 * is checked, on every page (see Anvil\Platform\Http\Middleware\EndOldSessions), and
 * renewed for the one session that goes on after a change. Sessions from before this
 * was checked have it too, so an upgrade signs nobody out. One without it says nothing
 * about the password it was signed in with, so it ends.
 */
final class SessionTie
{
    /** Where Laravel's guard "web" keeps it (Illuminate\Auth\SessionGuard::login()). */
    private const KEY = 'password_hash_web';

    /** Whether this session was signed in with a password that is no longer this person's. */
    public static function isBroken(Session $session, Authenticatable $user): bool
    {
        $guard = Auth::guard('web');

        // Signed in for this request only, not by the session: nothing to compare. (No page does this; tests do.)
        if ((string) $session->get($guard->getName()) !== (string) $user->getAuthIdentifier()) {
            return false;
        }

        $tie = $session->get(self::KEY);

        return ! is_string($tie) || ! hash_equals($guard->hashPasswordForCookie($user->getAuthPassword()), $tie);
    }

    /** The session goes on with the person's new password. */
    public static function renew(Session $session, #[\SensitiveParameter] string $passwordHash): void
    {
        $session->put(self::KEY, Auth::guard('web')->hashPasswordForCookie($passwordHash));
    }
}
