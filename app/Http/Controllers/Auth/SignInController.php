<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SignInRequest;
use App\Install\RestoredNotice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * Signing in and out. Signing in gives the session a new identity, and signing
 * out ends the session, so neither can be reused by someone else.
 */
class SignInController extends Controller
{
    public function create(Request $request): Response
    {
        // After a restore on the setup pages the page says so, once (see RestoredNotice for why it is a cookie).
        $restored = RestoredNotice::read($request);
        $response = response()->view('auth.login', ['restoredNotice' => $restored]);

        return $request->cookie(RestoredNotice::COOKIE) === null ? $response : $response->withCookie(RestoredNotice::forget());
    }

    public function store(SignInRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        return redirect()->intended(route('home'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
