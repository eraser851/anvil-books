<?php

namespace Anvil\Platform\Http\Controllers\Auth;

use Anvil\Platform\Lock\AppLock;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * The lock page, unlocking, "Lock now" and the page script's status question
 * (see Anvil\Platform\Lock\AppLock). All four are for someone signed in (the
 * "auth" middleware) and are let through by LockWhenIdle.
 *
 * The lock page shows the product and "Locked", and nothing of the person or
 * the books: no name, no business, no logo, no figure.
 */
class LockController
{
    /** What the page script is told when the lock is off. */
    private const OFF = ['locked' => false, 'seconds_left' => null];

    public function __construct(private readonly AppLock $lock) {}

    /** The lock page; or, when this session is not locked, the way back. */
    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $session = $request->session();

        if (! $this->lock->isLocked($session, $user)) {
            return redirect()->route('home');
        }

        $why = $this->lock->lockedBy($session, $user);
        $tries = $this->lock->wrongTries($user);

        return view('anvil-platform::auth.lock', [
            'reason' => $why['reason'] ?? 'idle',
            'minutes' => $why['minutes'] ?? $this->lock->minutes(),
            'tries' => $tries,
            'triesLeft' => max(0, AppLock::MAX_WRONG - $tries),
            'heldForm' => $this->lock->holdsForm($session),
        ]);
    }

    /**
     * The password typed on the lock page. Right: back to the page asked for,
     * with a new session identity. Wrong: counted; the fifth in 15 minutes signs
     * the person out.
     */
    public function unlock(Request $request): RedirectResponse
    {
        $user = $request->user();
        $session = $request->session();

        if (! $this->lock->isLocked($session, $user)) {
            return redirect()->route('home');
        }

        $password = $request->input('password');

        if (! is_string($password) || $password === '' || strlen($password) > 256) {
            return redirect()->route('lock.show')->withErrors(['password' => 'Type your password to unlock.']);
        }

        if (! Hash::check($password, (string) $user->getAuthPassword())) {
            $tries = $this->lock->wrongTry($user);

            if ($tries >= AppLock::MAX_WRONG) {
                return $this->signOut($request);
            }

            Log::info('A wrong password was typed on the lock page.', ['event' => 'lock.wrong_password', 'user' => $user->getAuthIdentifier(), 'tries' => $tries]);

            $left = AppLock::MAX_WRONG - $tries;

            return redirect()->route('lock.show')->withErrors([
                'password' => sprintf("That password isn't right. %d more %s, then %s signs you out.", $left, $left === 1 ? 'try' : 'tries', config('anvil.name')),
            ]);
        }

        [$return, $held] = $this->lock->unlock($session, $user);

        Log::info('The app was unlocked.', ['event' => 'lock.unlocked', 'user' => $user->getAuthIdentifier()]);

        $response = redirect()->to($return ?? route('home', absolute: false));

        if ($held !== null) {
            $response->withInput($held)->with(AppLock::RESEND_FLASH, true);
        }

        return $response;
    }

    /** "Lock now", from the account menu while the lock is on. */
    public function lockNow(Request $request): RedirectResponse
    {
        if (! $this->lock->isOn()) {
            return redirect()->route('home');
        }

        $this->lock->lockNow($request->session(), $request->user());

        return redirect()->route('lock.show');
    }

    /**
     * For the page script: whether this session is locked, and the seconds left
     * before it is. Asking does not count as use, and locks nothing by itself.
     */
    public function status(Request $request): JsonResponse
    {
        $left = $this->lock->secondsLeft($request->session(), $request->user());

        if ($left === null) {
            return response()->json(self::OFF);
        }

        return response()->json(['locked' => $left === 0, 'seconds_left' => $left])
            ->header('Cache-Control', 'no-store, private');
    }

    /** The fifth wrong password: signed out, as "Sign out" does, and told so on the sign-in page. */
    private function signOut(Request $request): RedirectResponse
    {
        $user = $request->user();
        $id = $user->getAuthIdentifier();

        $this->lock->forgetWrongTries($user);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        Log::warning('Five wrong passwords on the lock page signed someone out.', ['event' => 'lock.signed_out', 'user' => $id]);

        return redirect()->route('login')->with(AppLock::SIGNED_OUT_FLASH, true);
    }
}
