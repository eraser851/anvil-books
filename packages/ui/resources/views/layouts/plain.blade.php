@extends('anvil-ui::layouts.base')

{{--
    A centered card with no sidebar: error pages and, later, sign-in.

    Sections a page can fill:
      title    the browser tab title
      content  the card's contents
--}}

@section('body')
    <main class="plain-body" id="main">
        <div class="plain-card">
            <a class="brand" href="{{ url('/') }}">
                @if (($brandLogo ?? null) !== null)
                    <img src="{{ $brandLogo }}" alt="">
                @endif
                <span>{{ config('anvil.name') }}</span>
            </a>
            <div class="panel">
                @yield('content')
            </div>
        </div>
    </main>
@endsection
