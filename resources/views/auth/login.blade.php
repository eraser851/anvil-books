@extends('layouts.plain')

{{--
    A placeholder: there is no sign-in yet. It exists so setup has a place to
    send people when it finishes, and so the framework has a "login" route.
--}}

@section('title', 'Sign in')

@section('content')
    <div class="stack">
        <p class="eyebrow">Sign in</p>
        <h1>Signing in is not available yet</h1>
        <p class="muted">Signing in arrives in a later version. This pre-release has no sign-in form, so there is nothing to type here.</p>
        <p class="muted">If you have just finished setup, your account was saved. It will work once signing in exists.</p>
        <div class="cluster">
            <a class="button secondary" href="{{ url('/') }}">Go to the home page</a>
        </div>
    </div>
@endsection
