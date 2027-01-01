@extends('anvil-ui::layouts.split')

{{-- The one answer to every request without a good pass (see PasswordResetController): it never says which reason it was. --}}

@section('title', 'This page can no longer be used')

@section('content')
    <div class="stack">
        <h1>This page can no longer be used</h1>

        <p>It was used already, or it is more than 15 minutes old. Opening it now changed nothing.</p>
        <p>To try again, choose <strong>{{ config('anvil.name') }}: reset my password</strong> from the menu on the computer that runs {{ config('anvil.name') }}.</p>

        <div class="cluster">
            <a class="button secondary" href="{{ route('login') }}">Go to sign in</a>
        </div>
    </div>
@endsection
