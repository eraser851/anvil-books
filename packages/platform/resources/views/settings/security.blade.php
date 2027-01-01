@extends('anvil-ui::layouts.app')

{{--
    Settings > Security: changing one's own password, for everyone signed in (see
    Auth\PasswordController), and the app lock, for the owner only (see
    Anvil\Platform\Lock\AppLock and SecurityController).

    Given by SecurityController:
      chosen  "off", "5", "15" or "60": what is saved, or what was picked before a refused save
--}}

@section('title', 'Security')
@section('eyebrow', 'Settings')
@section('heading', 'Security')

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        @if (session(\Anvil\Platform\Http\Controllers\Auth\PasswordController::CHANGED_FLASH))
            <div class="notice success" role="status">
                <strong>Your password was changed.</strong>
                Every other browser signed in as you has been signed out. Each one asks for the new password at its next page.
            </div>
        @endif

        {{-- The summary's words are shorter than the field's, so they are in a bag of their own. --}}
        @include('anvil-ui::partials.error-summary', ['title' => 'Your password was not changed', 'fields' => ['save' => null], 'bag' => \Anvil\Platform\Http\Controllers\Auth\PasswordController::SUMMARY_BAG])

        @error('lock')
            @include('anvil-ui::partials.error-summary', ['title' => 'The lock needs fixing', 'fields' => ['lock' => 'field-lock-off']])
        @enderror

        <section class="panel" aria-labelledby="pw-title">
            <div class="panel-heading">
                <div>
                    <h2 id="pw-title">Your password</h2>
                </div>
            </div>

            <form method="post" action="{{ route('security.password.update') }}" class="stack" novalidate>
                @csrf

                <p>When you change it, every other browser signed in as you is signed out. This browser stays signed in.</p>

                <x-anvil-ui::field name="current_password" label="Current password" type="password" :secret="true" autocomplete="current-password" required />
                <x-anvil-ui::field name="password" label="New password" type="password" :secret="true" help="Use at least 12 characters. A few ordinary words in a row works well." autocomplete="new-password" required />
                <x-anvil-ui::field name="password_confirmation" label="Type the new password again" type="password" :secret="true" autocomplete="new-password" required />

                <div class="cluster">
                    <button type="submit" class="button primary">Change password</button>
                </div>
            </form>
        </section>

        @can('manage-security')
        <section class="panel" aria-labelledby="lock-title">
            <div class="panel-heading">
                <div>
                    <h2 id="lock-title">Lock {{ config('anvil.name') }} when it isn't used</h2>
                </div>
            </div>

            <div class="stack">
                <p>After a number of minutes without use, the next page asks for your password again. You stay signed in: the lock hides {{ config('anvil.name') }} until the password is typed. It is one setting for everyone who uses this install; each person unlocks with their own password.</p>

                <form method="post" action="{{ route('security.update') }}" class="stack" novalidate>
                    @csrf

                    <fieldset class="field" @error('lock') aria-describedby="field-lock-error" @enderror>
                        <legend>Lock after</legend>
                        <div class="stack-sm">
                            @foreach (['off' => 'Off', '5' => '5 minutes', '15' => '15 minutes', '60' => '60 minutes'] as $value => $label)
                                <label class="choice">
                                    <input type="radio" name="lock" id="field-lock-{{ $value }}" value="{{ $value }}" @checked($chosen === (string) $value)>
                                    <span>{{ $label }}@if ($value === 'off') <span class="muted">The default.</span>@endif</span>
                                </label>
                            @endforeach
                        </div>
                        @error('lock')
                            <p class="error" id="field-lock-error">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <div class="cluster">
                        <button type="submit" class="button secondary">Save</button>
                    </div>
                </form>

                <h3>How the lock works</h3>
                <ul>
                    <li>With JavaScript, a small script moves to the lock page when the time is up. Without it, the page already on screen stays visible until you click; the next page is the lock.</li>
                    <li>A form sent after the time is up is not saved. It is kept until you unlock, then you're asked to send it again (passwords and files in it are not kept).</li>
                    <li>Five wrong passwords in 15 minutes sign you out.</li>
                    <li>"Lock now" is in the account menu while the lock is on.</li>
                    <li>On the desktop app the same applies. The desktop app does not sign you in by itself, but once you have signed in it stays signed in for up to two hours without use, even if its window is closed and opened again, so the lock is what protects a screen left unattended.</li>
                </ul>
            </div>
        </section>
        @endcan
    </div>
@endsection
