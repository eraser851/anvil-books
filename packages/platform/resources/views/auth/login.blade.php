@extends('anvil-ui::layouts.split')

@section('title', 'Sign in')

@section('content')
    <div class="stack">
        <form method="post" action="{{ route('login.store') }}" class="stack" novalidate>
            @csrf

            <h1>Sign in to {{ config('anvil.name') }}</h1>

            @if (session('status'))
                <div class="notice success" role="status">
                    <strong>{{ session('status') }}</strong>
                </div>
            @endif

            {{-- After five wrong passwords on the lock page or in Settings > Security (see Anvil\Platform\Lock\AppLock). --}}
            @if (session(\Anvil\Platform\Lock\AppLock::SIGNED_OUT_FLASH))
                <div class="notice warning" role="alert">
                    <strong>You were signed out.</strong>
                    Five wrong passwords in 15 minutes sign you out.
                    @if (session(\Anvil\Platform\Lock\AppLock::SIGNED_OUT_FLASH) !== 'security')
                        What you were typing before the lock is not kept.
                    @endif
                </div>
            @endif

            {{-- The database went away in the middle of saving a new password (see Anvil\Platform\Password\QuietSave). --}}
            @if (session(\Anvil\Platform\Password\SetPassword::UNSURE_FLASH))
                <div class="notice warning" role="alert">
                    <strong>The connection to the database was lost while your new password was being saved.</strong>
                    It may not have been saved. Try the new password first.
                </div>
            @endif

            @if (! empty($restoredNotice))
                <div class="notice success" role="status">
                    <strong>{{ $restoredNotice }}</strong>
                </div>
            @endif

            @error('email')
                <div class="notice danger" role="alert">
                    <strong>You are not signed in</strong>
                    <a href="#field-email">{{ $message }}</a>
                </div>
            @enderror

            {{-- A plain text field: a product may give a person a sign-in name that is not an email address. A phone must not capitalize or correct it. --}}
            <x-anvil-ui::field name="email" label="Sign-in name or email address" type="text" :value="old('email', '')" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required />
            <x-anvil-ui::field name="password" label="Password" type="password" :secret="true" autocomplete="current-password" required />

            <div class="cluster">
                <button type="submit" class="button primary">Sign in</button>
            </div>
        </form>

        {{-- It starts nothing: it says where a forgotten password is reset, which is never on this page. --}}
        <details class="disclosure">
            <summary>Forgot your password?</summary>
            <div class="stack-sm">
                @if (\Anvil\Platform\Support\DesktopApp::isThis())
                    <p>On this computer, open the Start menu (on Linux, the applications menu) and choose <strong>{{ config('anvil.name') }}: reset my password</strong>. A page opens where you choose a new one.</p>
                @else
                    <p>This {{ config('anvil.name') }} runs on a server. A forgotten password is reset there, by whoever looks after the server, with this command:</p>
                    <p><code>php artisan anvil:password:reset</code></p>
                @endif
                <p>Nothing on this page resets anything, and nothing is sent by email.</p>
            </div>
        </details>
    </div>
@endsection
