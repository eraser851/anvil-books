@extends('anvil-ui::layouts.split')

{{--
    The lock page (see Anvil\Platform\Lock\AppLock). It shows the product and
    "Locked", and nothing of the person or the books: no name, no business, no
    logo (the platform leaves the uploaded logo out on this page), no figure.
    Focus starts in the password field, and the heading is announced.

    Given by LockController:
      reason     "idle" (the minutes passed) or "now" (Lock now)
      minutes    the minutes without use, for "idle"
      tries      wrong passwords in the last 15 minutes
      triesLeft  how many more sign the person out
      heldForm   whether a form sent while locked is waiting
--}}

@section('title', 'Locked')

@section('content')
    <div class="stack">
        <div class="stack-sm">
            <h1 aria-live="polite">Locked</h1>
            <p>
                @if ($reason === 'now')
                    You locked {{ config('anvil.name') }}.
                @else
                    {{ config('anvil.name') }} locked after {{ $minutes }} minutes without use.
                @endif
                You are still signed in; type your password to go on where you were.
            </p>
        </div>

        @if ($heldForm)
            <div class="notice warning" role="status">
                <strong>The form you sent was not saved.</strong>
                After you unlock, you go back to it with what you typed filled in again, to check and send again.
            </div>
        @endif

        @error('password')
            @if ($tries > 0)
                <div class="notice danger" role="alert">
                    <strong>Wrong password.</strong>
                    {{ $tries }} of 5 tries used in the last 15 minutes.
                </div>
            @endif
        @enderror

        <form method="post" action="{{ route('lock.unlock') }}" class="stack" novalidate>
            @csrf
            <x-anvil-ui::field name="password" label="Password" type="password" :secret="true" autocomplete="current-password" autofocus required />

            <div class="cluster">
                <button type="submit" class="button primary">Unlock</button>
            </div>
        </form>

        <form method="post" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="button secondary">Sign out instead</button>
        </form>
    </div>
@endsection
