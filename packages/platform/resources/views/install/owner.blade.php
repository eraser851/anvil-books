@extends('anvil-ui::layouts.split')

@section('title', 'Your account')

@section('content')
    <form method="post" action="{{ route('install.owner.store') }}" class="stack-lg" novalidate>
        @csrf

        @include('anvil-platform::install.partials.heading', ['step' => 'owner', 'title' => 'Your account'])

        <p class="muted">This is the owner account for {{ config('anvil.name') }}. You sign in with this email address and password once setup is done.</p>

        <div class="notice info">
            <strong>Moving from another install?</strong>
            If you have an export from another install of the same version, <a href="{{ route('install.import') }}">import it</a> instead of creating a new account. The accounts and data come with it.
            If you have an encrypted backup (a <code>.anvilbak</code> file) and its key file or passphrase, <a href="{{ route('install.restore') }}">restore it</a> instead.
        </div>

        @include('anvil-platform::install.partials.errors')

        <div class="stack">
            <x-anvil-ui::field name="name" label="Your name" :value="$values['name']" autocomplete="name" required />
            <x-anvil-ui::field name="email" label="Email address" type="email" :value="$values['email']" autocomplete="email" required />

            @php
                $passwordHelp = $passwordChosen
                    ? 'A password is already chosen. Leave both boxes empty to keep it.'
                    : 'Use at least 12 characters. A few ordinary words in a row works well. '.config('anvil.name')." can't read your password.";
            @endphp
            <x-anvil-ui::field name="password" label="Password" type="password" :secret="true" autocomplete="new-password" :required="! $passwordChosen" :help="$passwordHelp" />
            <x-anvil-ui::field name="password_confirmation" label="Type the password again" type="password" :secret="true" autocomplete="new-password" :required="! $passwordChosen" />
        </div>

        <div class="cluster">
            <a class="button secondary" href="{{ route('install.database') }}">Back</a>
            <button type="submit" class="button primary">Continue</button>
        </div>
    </form>
@endsection
