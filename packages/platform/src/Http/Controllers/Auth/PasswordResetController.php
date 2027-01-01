<?php

namespace Anvil\Platform\Http\Controllers\Auth;

use Anvil\Platform\Password\PasswordRule;
use Anvil\Platform\Password\QuietSave;
use Anvil\Platform\Password\ResetPass;
use Anvil\Platform\Password\ResetPassPage;
use Anvil\Platform\Password\SetPassword;
use Anvil\Platform\StorageException;
use Anvil\Platform\Support\DesktopApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response as AnyResponse;

/**
 * The page the desktop app's menu item "reset my password" opens (see
 * Anvil\Platform\Password\ResetPass for the one-time pass behind it). On a server it does
 * not exist: a forgotten password is reset there with a command, and nothing on the web
 * starts or helps that.
 *
 * Without a good pass, whatever the reason, every address here answers with one and the same
 * page, which changes nothing and does not say which reason it was. Setting the password
 * signs nobody in: the person goes to the sign-in page and types it.
 */
class PasswordResetController
{
    /**
     * Takes the pass from the local page the launcher opened (see ResetPassPage), and gives
     * this browser the right to the page below.
     *
     * The route has no session and no forgery check. The secret is what proves the request,
     * and the page that sends it is a file, so the browser sends no cookie with it. A session
     * is started here only once the secret was right, and then always a new one. Without it
     * nothing at all happens, and no cookie goes back either: one would take the place of the
     * cookie of a browser that was let in a moment before (the Back button, a second press).
     */
    public function open(Request $request, StartSession $session): AnyResponse
    {
        abort_unless(DesktopApp::isThis(), 404);

        $right = ResetPass::spend($request, $request->post(ResetPassPage::FIELD));

        if ($right === null) {
            return self::cannotBeUsed();
        }

        try {
            return QuietSave::run('password.pass_not_saved', $right['user'], static fn (): AnyResponse => $session->handle($request, static function (Request $request) use ($right): RedirectResponse {
                $request->session()->invalidate();
                ResetPass::hold($request->session(), $right);

                return redirect()->route('password.reset', status: 303)->header('Cache-Control', 'no-store, private');
            }));
        } catch (StorageException) {
            return self::cannotBeUsed();
        }
    }

    public function show(Request $request): Response
    {
        abort_unless(DesktopApp::isThis(), 404);

        $pass = ResetPass::current($request);

        return $pass === null ? self::cannotBeUsed() : self::page(response()->view('anvil-platform::auth.reset-password', [
            'person' => (string) $pass['user']->getAttribute('name'),
            'until' => $pass['until'],
        ]));
    }

    public function store(Request $request, SetPassword $set): RedirectResponse|Response
    {
        abort_unless(DesktopApp::isThis(), 404);

        $pass = ResetPass::current($request);

        if ($pass === null) {
            return self::cannotBeUsed();
        }

        $problems = PasswordRule::problems($request->input('password'), $request->input('password_confirmation'));

        if ($problems !== []) {
            return redirect()->route('password.reset')->withErrors($problems);
        }

        try {
            $done = $set->reset(
                (int) $pass['user']->getAuthIdentifier(),
                $request->input('password'),
                SetPassword::FROM_THE_MENU,
                static fn (): bool => ResetPass::useUp($request),
            );
        } catch (StorageException $exception) {
            if ($exception->mayBeSaved()) {
                // If it was saved, the pass is used up, and the page before this one says nothing of that.
                return $this->toSignIn($request)->with(SetPassword::UNSURE_FLASH, true);
            }

            return redirect()->route('password.reset')->withErrors(['save' => 'It could not be saved. Check that this site may write to the data folder, then try again.']);
        }

        if (! $done) {
            return self::cannotBeUsed();
        }

        return $this->toSignIn($request)->with('status', 'Your password was changed. Sign in with the new one.');
    }

    /** This browser's session ends too: it may have been signed in, or locked, and it held the pass. */
    private function toSignIn(Request $request): RedirectResponse
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private static function cannotBeUsed(): Response
    {
        return self::page(response()->view('anvil-platform::auth.reset-password-used', status: 403));
    }

    /** Never kept by the browser: going back to it after the password is set must ask again. */
    private static function page(Response $response): Response
    {
        return $response->header('Cache-Control', 'no-store, private');
    }
}
