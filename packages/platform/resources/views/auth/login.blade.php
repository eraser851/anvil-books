@extends('anvil-ui::layouts.split')

@section('title', 'Sign in')

@section('content')
    <form method="post" action="{{ route('login.store') }}" class="stack" novalidate>
        @csrf

        <div class="stack-sm">
            <p class="eyebrow">Sign in</p>
            <h1>Sign in to {{ config('anvil.name') }}</h1>
        </div>

        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        {{-- After five wrong passwords on the lock page (see Anvil\Platform\Lock\AppLock). --}}
        @if (session(\Anvil\Platform\Lock\AppLock::SIGNED_OUT_FLASH))
            <div class="notice warning" role="alert">
                <strong>You were signed out.</strong>
                Five wrong passwords in 15 minutes sign you out. What you were typing before the lock is not kept.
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
@endsection
