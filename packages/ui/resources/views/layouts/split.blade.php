@extends('anvil-ui::layouts.base')

{{--
    Sign-in and the setup steps (BM13): a calm identity panel in the sidebar's
    colors beside the form. The panel has the product's tiled icon (or an uploaded
    logo, on its plate) and name, the product's one-line promise with one word in
    the sidebar's accent, and a quiet status line. Below 760 px it folds into a
    compact header above the form, so the form is never hidden.

    Sections a page can fill:
      title    the browser tab title
      status   the panel's status line, for example "Setup · step 2 of 5"
               (default: the version, when this copy knows it)
      content  the card's contents

    From the platform: $brandLogo, $brandMark (mark, tile) and $promise (the
    product's summary with its accent word, as HTML made from escaped text).
--}}

@php
    $status = trim($__env->yieldContent('status'));
    $version = config('anvil.version');
    $installDir = config('anvil.update.install_dir');

    $statusParts = array_values(array_filter([
        $status !== '' ? $status : (is_string($version) && $version !== '' ? 'Version '.$version : null),
        is_string($installDir) && $installDir !== '' ? 'Runs on this computer' : null,
    ]));
@endphp

@section('body')
    <a class="skip-link" href="#main">Skip to the page</a>

    <div class="split-body">
        <header class="split-panel">
            <a class="brand" href="{{ url('/') }}">
                @if (($brandLogo ?? null) !== null)
                    <span class="brand-logo"><img src="{{ $brandLogo }}" alt=""></span>
                @elseif (($brandMark ?? null) !== null)
                    <img class="brand-tile" src="{{ $brandMark['tile'] }}" alt="" width="44" height="44">
                @endif
                <span>{{ config('anvil.name') }}</span>
            </a>
            @if (($promise ?? null) !== null)
                <p class="split-line">{{ $promise }}</p>
            @endif
            @if ($statusParts !== [])
                <p class="split-status">{{ implode(' · ', $statusParts) }}</p>
            @endif
        </header>

        <main id="main" class="split-main" tabindex="-1">
            <div class="panel">
                @yield('content')
            </div>
        </main>
    </div>
@endsection
