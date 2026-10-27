@extends('anvil-ui::layouts.base')

{{--
    A centered card with no sidebar: the error pages. A skip link, a header with
    the brand, and the card in main.

    Sections a page can fill:
      title    the browser tab title
      content  the card's contents

    From the platform: $brandLogo (an uploaded or configured logo, or null) and
    $brandMark (the product's mark for light pages and its tiled icon for dark
    ones: mark, tile; or null). A logo takes the mark's place.
--}}

@section('body')
    <a class="skip-link" href="#main">Skip to the page</a>

    <div class="plain-body">
        <div class="plain-card">
            <header>
                <a class="brand" href="{{ url('/') }}">
                    @if (($brandLogo ?? null) !== null)
                        <img src="{{ $brandLogo }}" alt="">
                    @elseif (($brandMark ?? null) !== null)
                        <img class="brand-mark on-light" src="{{ $brandMark['mark'] }}" alt="" width="49" height="34">
                        <img class="brand-mark on-dark" src="{{ $brandMark['tile'] }}" alt="" width="38" height="38">
                    @endif
                    <span>{{ config('anvil.name') }}</span>
                </a>
            </header>
            <main id="main" tabindex="-1">
                <div class="panel">
                    @yield('content')
                </div>
            </main>
        </div>
    </div>
@endsection
