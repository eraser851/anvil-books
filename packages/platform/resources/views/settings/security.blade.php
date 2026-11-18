@extends('anvil-ui::layouts.app')

{{--
    Settings > Security: the app lock, for the owner only (see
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

        @include('anvil-ui::partials.error-summary', ['title' => 'The lock needs fixing', 'fields' => ['lock' => 'field-lock-off']])

        <section class="panel" aria-labelledby="lock-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Security</p>
                    <h2 id="lock-title">Lock {{ config('anvil.name') }} when it isn't used</h2>
                </div>
                <span class="pill">Owner only</span>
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
                        <button type="submit" class="button primary">Save</button>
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
    </div>
@endsection
