@extends('anvil-ui::layouts.base')

{{--
    The application layout: sidebar on the left, page on the right.

    Sections a page can fill:
      title    the browser tab title
      eyebrow  the small label above the heading
      heading  the page heading (also the tab title if "title" is empty)
      actions  buttons at the right of the heading
      content  the page

    The navigation is the application's own: the view named by
    config('anvil.views.navigation').
    From the platform:
      $brandLogo      the logo to show beside the name, on a small plate, or null
                      (see Anvil\Platform\Support\BrandLogo);
      $brandIcon      the product's small icon, shown beside the name when there is no logo, or null;
      $sidebarStatus  one quiet line at the top of the sidebar footer, or null:
                      text, and optionally link and href, and tone (warning or danger) for the link.
--}}

@use('Anvil\Ui\Omarchy')
@use('Anvil\Ui\OmarchyLook')
@use('Anvil\Ui\Palettes')
@use('Anvil\Ui\Http\Controllers\AppearanceController')

@section('body')
    <a class="skip-link" href="#main">Skip to the page</a>

    <div class="app-shell">
        <aside class="sidebar">
            <a class="brand" href="{{ route('home') }}">
                {{-- The logo is from this site only (the upload, or a path in public/): remote images are not allowed. --}}
                @if (($brandLogo ?? null) !== null)
                    <span class="brand-logo"><img src="{{ $brandLogo }}" alt=""></span>
                @elseif (($brandIcon ?? null) !== null)
                    <img class="brand-icon" src="{{ $brandIcon }}" alt="" width="28" height="28">
                @endif
                <span>{{ config('anvil.name') }}</span>
            </a>

            @include(config('anvil.views.navigation'))

            @php
                $omarchyOption = Omarchy::offered() ? ($appearance->omarchy ?? Omarchy::current()) : null;
                $toggleLabel = 'Color mode: '.($appearance->lockedMode ?? $appearance->mode).'.';

                if ($appearance->lockedMode !== null) {
                    $toggleLabel .= ' '.($appearance->palette === Palettes::OMARCHY ? 'Your Omarchy theme decides light or dark.' : Palettes::label($appearance->palette).' is dark only.');
                }
            @endphp

            <div class="sidebar-footer">
                @if (($sidebarStatus ?? null) !== null)
                    <p class="sidebar-status">{{ $sidebarStatus['text'] }}@if (($sidebarStatus['link'] ?? null) !== null)@if ($sidebarStatus['text'] !== '') · @endif<a href="{{ $sidebarStatus['href'] }}" @if (($sidebarStatus['tone'] ?? null) !== null) class="is-{{ $sidebarStatus['tone'] }}" @endif>{{ $sidebarStatus['link'] }}</a>@endif</p>
                @endif

                <label for="palette-select">Theme</label>
                <select id="palette-select" data-palette-select>
                    @foreach (Palettes::shipped() as $key)
                        <option value="{{ $key }}" @if (Palettes::isDarkOnly($key)) data-mode-locked="dark" @endif @selected($appearance->palette === $key)>{{ Palettes::label($key) }}</option>
                    @endforeach
                    @if ($appearance->hasSavedCustom())
                        <option value="{{ Palettes::CUSTOM }}"
                                data-href="{{ route('appearance.custom', ['v' => $appearance->customHash()]) }}"
                                @selected($appearance->palette === Palettes::CUSTOM && $appearance->customSource === 'own')>{{ Palettes::label(Palettes::CUSTOM) }}</option>
                    @elseif ($appearance->usesCustom())
                        <option value="{{ Palettes::CUSTOM }}"
                                data-href="{{ route('appearance.everyone', ['v' => $appearance->everyone->customHash()]) }}"
                                selected>{{ Palettes::label(Palettes::CUSTOM) }}</option>
                    @endif
                    @if ($omarchyOption instanceof OmarchyLook)
                        <option value="{{ Palettes::OMARCHY }}"
                                data-href="{{ AppearanceController::omarchyHref($omarchyOption) }}"
                                data-mode-locked="{{ $omarchyOption->mode() }}"
                                @selected($appearance->palette === Palettes::OMARCHY)>{{ Palettes::label(Palettes::OMARCHY) }}</option>
                    @endif
                </select>
                <button type="button" data-theme-toggle aria-label="{{ $toggleLabel }}" @disabled($appearance->lockedMode !== null)>
                    Mode: <span data-theme-label>{{ ucfirst($appearance->lockedMode ?? $appearance->mode) }}</span>
                </button>

                @auth
                    <form method="post" action="{{ route('logout') }}" class="stack-sm">
                        @csrf
                        <p class="signed-in">Signed in as {{ auth()->user()->name }}</p>
                        <button type="submit">Sign out</button>
                    </form>
                @endauth
            </div>
        </aside>

        <div class="page-wrap">
            <header class="topbar">
                <div>
                    @hasSection('eyebrow')
                        <p class="eyebrow">@yield('eyebrow')</p>
                    @endif
                    <h1>@yield('heading', config('anvil.name'))</h1>
                </div>
                @hasSection('actions')
                    <div class="cluster">@yield('actions')</div>
                @endif
            </header>

            <main id="main" class="page-content" tabindex="-1">
                @yield('content')
            </main>
        </div>
    </div>
@endsection
