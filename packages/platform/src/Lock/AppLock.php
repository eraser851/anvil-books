<?php

namespace Anvil\Platform\Lock;

use Anvil\Core\Clock;
use Anvil\Platform\SettingsStore;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The app lock (Settings > Security): after 5, 15 or 60 minutes without use,
 * the next page asks the person signed in for their own password again. They
 * stay signed in; the lock only hides the app until the password is typed.
 *
 * It is a fact on the server, kept in the session, never a timer in the page:
 *
 *  - every request of someone signed in notes the time (LockWhenIdle), except
 *    the lock's own addresses and the page script's status question;
 *  - a request that comes more than the set minutes after the last one finds
 *    the session locked, and so does every one after it until the right
 *    password is typed, even if the lock is switched off meanwhile;
 *  - the time is the shared clock's (Anvil\Core\Clock), in whole seconds;
 *  - the session belongs to one browser, so each browser has its own lock.
 *
 * Wrong passwords are counted per account for 15 minutes, on the lock page and
 * where a password is changed (Settings > Security) together; the fifth signs the
 * person out (LockController, PasswordController). The page script (resources/js/lock.js) only
 * moves to the lock page sooner: without script, the page already on screen
 * stays visible until the next click, which then finds the lock.
 */
final class AppLock
{
    /** Wrong passwords that sign the person out, and the minutes they are counted over. */
    public const MAX_WRONG = 5;

    public const WRONG_MINUTES = 15;

    /** Flashed for the page after unlocking, when a form sent while locked was held. */
    public const RESEND_FLASH = 'anvil_lock_resend';

    /** Flashed for the sign-in page after five wrong passwords: true from the lock page, "security" from Settings > Security. */
    public const SIGNED_OUT_FLASH = 'anvil_lock_signed_out';

    /** Session keys. They hold times, a flag, an address of this site and a form's text: nothing secret. */
    private const LAST = 'anvil_lock.last';

    private const LOCKED = 'anvil_lock.locked';

    private const RETURN_TO = 'anvil_lock.return';

    private const PAGE = 'anvil_lock.page';

    private const HELD = 'anvil_lock.held';

    /** A form's text is kept while locked only up to this size (bytes of JSON); more is not kept. */
    private const MAX_HELD_BYTES = 65536;

    public function __construct(private readonly SettingsStore $settings) {}

    /** The minutes without use the lock waits, or null when it is off. */
    public function minutes(): ?int
    {
        return $this->settings->lockMinutes();
    }

    public function isOn(): bool
    {
        return $this->minutes() !== null;
    }

    /**
     * Whether this session is locked now for this person. A session that has
     * been locked stays locked until unlock(); one that is not is locked once
     * the minutes have passed since its last use (and then is marked so).
     */
    public function isLocked(Session $session, Authenticatable $user): bool
    {
        if ($this->lockedBy($session, $user) !== null) {
            return true;
        }

        $minutes = $this->minutes();
        $last = $this->lastUse($session, $user);

        if ($minutes === null || $last === null) {
            return false;
        }

        if (self::now() - $last > $minutes * 60) {
            $session->put(self::LOCKED, ['user' => (string) $user->getAuthIdentifier(), 'reason' => 'idle', 'minutes' => $minutes]);

            return true;
        }

        return false;
    }

    /**
     * Why this session is locked ("idle", with the minutes, or "now", for Lock
     * now), or null when it is not marked as locked for this person.
     *
     * @return array{reason: string, minutes: int|null}|null
     */
    public function lockedBy(Session $session, Authenticatable $user): ?array
    {
        $locked = $session->get(self::LOCKED);

        if (! is_array($locked) || ($locked['user'] ?? null) !== (string) $user->getAuthIdentifier()) {
            return null;
        }

        return [
            'reason' => ($locked['reason'] ?? null) === 'now' ? 'now' : 'idle',
            'minutes' => is_int($locked['minutes'] ?? null) ? $locked['minutes'] : null,
        ];
    }

    /** Seconds left before the lock, for the page script: 0 when it is locked or due. Changes nothing. */
    public function secondsLeft(Session $session, Authenticatable $user): ?int
    {
        $minutes = $this->minutes();

        if ($this->lockedBy($session, $user) !== null) {
            return 0;
        }

        if ($minutes === null) {
            return null;
        }

        $last = $this->lastUse($session, $user) ?? self::now();

        return max(0, $minutes * 60 - (self::now() - $last));
    }

    /** Note a request as use, and the page it showed (a GET of a whole page), to come back to. */
    public function touch(Session $session, Authenticatable $user, ?string $page = null): void
    {
        $session->put(self::LAST, ['user' => (string) $user->getAuthIdentifier(), 'at' => self::now()]);

        if ($page !== null && self::isOwnPath($page)) {
            $session->put(self::PAGE, $page);
        }
    }

    /** Lock now ("Lock now" in the account menu). */
    public function lockNow(Session $session, Authenticatable $user): void
    {
        $session->put(self::LOCKED, ['user' => (string) $user->getAuthIdentifier(), 'reason' => 'now', 'minutes' => null]);
        $session->put(self::RETURN_TO, $session->get(self::PAGE));
    }

    /** Remember the page asked for while locked, to go to after the right password. */
    public function rememberPage(Session $session, string $path): void
    {
        if (self::isOwnPath($path)) {
            $session->put(self::RETURN_TO, $path);
        }
    }

    /**
     * Keep a form sent while locked: it is not carried out. After the right
     * password the person goes back to the page the form was on, with what they
     * typed filled in again where the page allows, and is asked to send it
     * again. Passwords, passphrases, keys, tokens and files are never kept, and
     * a form bigger than 64 KB is not kept at all.
     *
     * @param  array<string, mixed>  $input
     */
    public function holdForm(Session $session, array $input): void
    {
        $kept = [];

        foreach ($input as $name => $value) {
            if (! is_string($name) || str_starts_with($name, '_') || preg_match('/pass|secret|token|key|code/i', $name) === 1) {
                continue;
            }

            $kept[$name] = $value;
        }

        $json = json_encode($kept);

        $session->put(self::HELD, [
            'input' => $json !== false && strlen($json) <= self::MAX_HELD_BYTES ? $kept : [],
        ]);
        $session->put(self::RETURN_TO, $session->get(self::PAGE));
    }

    /** Whether a form sent while locked is waiting. */
    public function holdsForm(Session $session): bool
    {
        return is_array($session->get(self::HELD));
    }

    /**
     * Unlock after the right password: a new session identity (as signing in
     * gives), the wrong tries forgotten, the time of use now. Returns where to
     * go (a path of this site) and the held form's text, or null when there was
     * no form.
     *
     * @return array{0: string|null, 1: array<string, mixed>|null}
     */
    public function unlock(Session $session, Authenticatable $user): array
    {
        $return = $session->get(self::RETURN_TO);
        $held = $session->get(self::HELD);

        $session->forget([self::LOCKED, self::RETURN_TO, self::HELD]);
        $session->migrate(true);
        $this->touch($session, $user);
        $this->forgetWrongTries($user);

        return [
            is_string($return) && self::isOwnPath($return) ? $return : null,
            is_array($held) && is_array($held['input'] ?? null) ? $held['input'] : null,
        ];
    }

    /**
     * Look at one password this person typed: right or wrong, and how many wrong ones there
     * have been in the last 15 minutes.
     *
     * It is counted before it is looked at, so of any number of requests at the same moment
     * only MAX_WRONG are. After that no password is looked at, right or wrong, until the
     * count is forgotten: by a right one, by signing in, by a reset, or after the 15 minutes.
     *
     * A right one forgets the count, whatever the caller does next. Its own try is not taken
     * off again: the count may have been forgotten meanwhile (by signing in, in another
     * browser), the rate limiter cannot subtract only when something is there, and the count
     * would be left below zero.
     *
     * Where the count cannot be kept (the cache is switched off, or drops what it is given), a right
     * password is still right, and one wrong one is treated as the last: nobody can go on
     * guessing without being counted, and the log says why.
     *
     * @param  Closure(): bool  $isRight
     */
    public function tryPassword(Authenticatable $user, Closure $isRight): PasswordTry
    {
        $count = $this->countOne($user);

        if (($count === null || $count <= self::MAX_WRONG) && $isRight() === true) {
            $this->forgetWrongTries($user);

            return PasswordTry::right();
        }

        if ($count === null) {
            Log::error('Wrong passwords cannot be counted, because the cache keeps nothing. Each one signs the person out.', ['event' => 'lock.not_counted', 'user' => $user->getAuthIdentifier()]);
        }

        return PasswordTry::wrong($count ?? self::MAX_WRONG);
    }

    public function wrongTries(Authenticatable $user): int
    {
        return max(0, RateLimiter::attempts(self::wrongKey($user)));
    }

    public function forgetWrongTries(Authenticatable $user): void
    {
        RateLimiter::clear(self::wrongKey($user));
    }

    /**
     * The fifth wrong password signs the person out, as "Sign out" does. The sign-in page says
     * so (SIGNED_OUT_FLASH). The count stays, for requests that are still on their way, until
     * the person signs in with the right password (see SignInRequest).
     */
    public function signOut(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** A path of this site (starting with one slash), never another site's address. */
    public static function isOwnPath(string $path): bool
    {
        return str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '\\') && preg_match('/[\x00-\x1f\x7f]/', $path) !== 1 && strlen($path) <= 2048;
    }

    private function lastUse(Session $session, Authenticatable $user): ?int
    {
        $last = $session->get(self::LAST);

        if (! is_array($last) || ($last['user'] ?? null) !== (string) $user->getAuthIdentifier() || ! is_int($last['at'] ?? null)) {
            return null;
        }

        return $last['at'];
    }

    /**
     * Count one try: how many there are now, or null when they are not being kept. A count
     * that was forgotten in this same moment is begun again, so it is asked for twice.
     */
    private function countOne(Authenticatable $user): ?int
    {
        for ($i = 0; $i < 2; $i++) {
            $count = (int) RateLimiter::hit(self::wrongKey($user), self::WRONG_MINUTES * 60);

            if ($count > 0) {
                return $count;
            }
        }

        return null;
    }

    private static function wrongKey(Authenticatable $user): string
    {
        return 'app-lock|'.$user->getAuthIdentifier();
    }

    private static function now(): int
    {
        return Clock::utc()->getTimestamp();
    }
}
