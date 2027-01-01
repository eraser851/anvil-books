@extends('anvil-ui::layouts.split')

{{--
    Choosing a new password for a forgotten one, on the desktop app (see
    Anvil\Platform\Password\ResetPass). It opens from this computer's menu only.

    Given by PasswordResetController:
      person  whose password it is
      until   when the page stops working (UTC; shown on the install's clock)
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Core\Product')

@section('title', 'Choose a new password')

@section('content')
    <form method="post" action="{{ route('password.reset.store') }}" class="stack" novalidate>
        @csrf

        <h1>Choose a new password</h1>

        @include('anvil-ui::partials.error-summary', ['title' => 'Your password was not changed', 'fields' => ['save' => null]])

        <p>For {{ $person }}. This page was opened from this computer's menu. It works once, for 15 minutes, until {{ Clock::shown($until, 'g:i A') }}.</p>

        <x-anvil-ui::field name="password" label="New password" type="password" :secret="true" help="Use at least 12 characters. A few ordinary words in a row works well." autocomplete="new-password" required />
        <x-anvil-ui::field name="password_confirmation" label="Type the new password again" type="password" :secret="true" autocomplete="new-password" required />

        <p>Every signed-in browser is signed out. Nothing in your {{ Product::word('data') }} changes.</p>

        <div class="cluster">
            <button type="submit" class="button primary">Set the new password</button>
        </div>
    </form>
@endsection
