@extends('layouts.base')

{{--
    The application layout: sidebar on the left, page on the right.

    Sections a page can fill:
      title    the browser tab title
      eyebrow  the small label above the heading
      heading  the page heading (also the tab title if "title" is empty)
      actions  buttons at the right of the heading
      content  the page
--}}

@use('Anvil\Ui\Palettes')

@section('body')
    <a class="skip-link" href="#main">Skip to the page</a>

    <div class="app-shell">
        <aside class="sidebar">
            <a class="brand" href="{{ route('home') }}">
                {{-- The logo is from this site only (the upload, or a path in public/): remote images are not allowed. --}}
                @if ($brandLogo !== null)
                    <img src="{{ $brandLogo }}" alt="">
                @endif
                <span>{{ config('anvil.name') }}</span>
            </a>

            <nav class="main-nav" aria-label="Main">
                <p class="nav-label">Workspace</p>
                <ul>
                    <li><a href="{{ route('home') }}" @if (request()->routeIs('home')) aria-current="page" @endif>Home</a></li>
                    <li><a href="{{ route('appearance.edit') }}" @if (request()->routeIs('appearance.edit')) aria-current="page" @endif>Appearance</a></li>
                    <li><a href="{{ route('branding.edit') }}" @if (request()->routeIs('branding.edit')) aria-current="page" @endif>Branding</a></li>
                    <li><a href="{{ route('export.show') }}" @if (request()->routeIs('export.show')) aria-current="page" @endif>Export</a></li>
                    @can('manage-backups')
                        <li><a href="{{ route('backups.show') }}" @if (request()->routeIs('backups.show')) aria-current="page" @endif>Backups</a></li>
                    @endcan
                    @can('manage-updates')
                        <li><a href="{{ route('updates.show') }}" @if (request()->routeIs('updates.show')) aria-current="page" @endif>Updates</a></li>
                    @endcan
                    @if (config('anvil.design_page'))
                        <li><a href="{{ route('design') }}" @if (request()->routeIs('design')) aria-current="page" @endif>Design system</a></li>
                    @endif
                </ul>
            </nav>

            <div class="sidebar-footer">
                <label for="palette-select">Theme</label>
                <select id="palette-select" data-palette-select>
                    @foreach (Palettes::shipped() as $key)
                        <option value="{{ $key }}" @selected($appearance->palette === $key)>{{ Palettes::label($key) }}</option>
                    @endforeach
                    @if ($appearance->hasSavedCustom())
                        <option value="{{ Palettes::CUSTOM }}"
                                data-href="{{ route('appearance.custom', ['v' => $appearance->customHash()]) }}"
                                @selected($appearance->palette === Palettes::CUSTOM)>{{ Palettes::label(Palettes::CUSTOM) }}</option>
                    @endif
                </select>
                <button type="button" data-theme-toggle aria-label="Color mode: {{ $appearance->mode }}.">
                    Mode: <span data-theme-label>{{ ucfirst($appearance->mode) }}</span>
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

            <main id="main" class="page-content">
                @yield('content')
            </main>
        </div>
    </div>
@endsection
