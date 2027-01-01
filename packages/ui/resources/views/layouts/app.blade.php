@extends('anvil-ui::layouts.base')

{{--
    The application layout: the rail on the left, the page on the right.

    Sections a page can fill:
      title    the browser tab title
      eyebrow  the small line above the heading
      heading  the page heading (also the tab title if "title" is empty)
      actions  buttons at the right of the heading
      content  the page

    The application names its own views (config('anvil.views')):
      navigation           the rail's links, a <nav class="main-nav">. It is drawn twice: in
                           the rail, and in the phone's menu. A link may hold an icon
                           (Anvil\Ui\Icon) in a <span class="nav-glyph"> before its words, and
                           a second list (<ul class="nav-secondary">) is pinned to the rail's
                           foot (Settings);
      settings_navigation  optional: drawn at the top of the page, above the content, on
                           every page. The view decides for itself whether it shows (the
                           list of Settings pages shows on a Settings page only).

    From the platform:
      $brandLogo         the logo to show beside the name, on a small plate, or null
                         (see Anvil\Platform\Support\BrandLogo);
      $brandIcon         the product's small icon, shown beside the name when there is no logo, or null;
      $organizationName  the business's (or household's) name for the top line, or null;
      $signedInRole      a word under the signed-in person's name ("Owner"), or null;
      $sidebarStatus     one quiet line under the signed-in person, or null: text, and
                         optionally link and href, and tone (warning or danger) for the link;
      $printLine         one small line at the top of a printed page (whose page it is and when
                         it was printed), or null. It is not shown on a screen;
      $appLock           while the app lock is on: lockNow (the address "Lock now" posts to),
                         seconds (left before the lock), status and page (the addresses the
                         page script asks and goes to); or null when the lock is off;
      $pageNotice        one sentence to show above the page once (a form held while the app
                         was locked), or null.

    The shape (see shell.css): the rail holds the mark and the name, the links as soft pills,
    and who is signed in pinned at its foot. The page starts with a slim top line: the
    business's name, then the search box of a product that names one (config('anvil.search'))
    and three small controls, Theme (a plain <details> with the list),
    Mode and Sign out (and Lock now while the app lock is on). Up to 760 px the rail is not
    shown: the top line starts with a menu (a plain <details> again, so it opens and closes
    without JavaScript) that holds the same links and who is signed in. A backup line that
    needs attention (one that failed or is overdue) stays in sight there, under the top line.
--}}

@use('Anvil\Ui\Icon')
@use('Anvil\Ui\Omarchy')
@use('Anvil\Ui\Palettes')
@use('Anvil\Ui\TopSearch')

@section('body')
    <a class="skip-link" href="#main">Skip to the page</a>

    @php
        $omarchyOption = Omarchy::offered() ? ($appearance->omarchy ?? Omarchy::current()) : null;
        $modeNow = $appearance->lockedMode ?? $appearance->mode;
        $toggleLabel = 'Color mode: '.$modeNow.'.';

        if ($appearance->lockedMode !== null) {
            $toggleLabel .= ' '.($appearance->palette === Palettes::OMARCHY ? 'Your Omarchy theme decides light or dark.' : Palettes::label($appearance->palette).' is dark only.');
        }

        // A line with a tone asks for something (a backup failed, or is overdue).
        $statusLine = $sidebarStatus ?? null;
        $statusNeedsAttention = $statusLine !== null && ($statusLine['tone'] ?? null) !== null;
        $person = auth()->user();
        $initial = $person !== null ? mb_strtoupper(mb_substr(trim((string) $person->name), 0, 1)) : '';
    @endphp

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

            @if ($person !== null)
                <div class="sidebar-footer">
                    @include('anvil-ui::partials.user-card', ['person' => $person, 'initial' => $initial, 'role' => $signedInRole ?? null, 'status' => $statusLine])
                </div>
            @endif
        </aside>

        <div class="page-wrap">
            {{-- The top line is the page's banner: the business's name and the buttons. --}}
            <header class="top-line">
                {{-- The phone's menu (up to 760 px, where the rail is not shown): the same links and who is signed in. --}}
                <details class="phone-menu">
                    <summary>{{ Icon::svg('menu') }}@if (($brandLogo ?? null) === null && ($brandIcon ?? null) !== null)<img class="brand-icon" src="{{ $brandIcon }}" alt="" width="22" height="22">@endif<span>{{ config('anvil.name') }}</span><span class="visually-hidden">: menu</span></summary>
                    <div class="phone-menu-panel">
                        @include(config('anvil.views.navigation'))
                        @if ($person !== null)
                            @include('anvil-ui::partials.user-card', ['person' => $person, 'initial' => $initial, 'role' => $signedInRole ?? null, 'status' => $statusLine])
                        @endif
                    </div>
                </details>

                @if (($organizationName ?? null) !== null)
                    <p class="organization">{{ $organizationName }}</p>
                @endif

                {{-- The search of a product that names one (Anvil\Ui\TopSearch). Without it, not a space more is sent. --}}@if (($topSearch = TopSearch::here()) !== null)
                    @include('anvil-ui::partials.top-search', ['search' => $topSearch])
                @endif<div class="utilities">
                    <details class="util-menu">
                        <summary class="icon-button">{{ Icon::svg('theme') }}<span class="visually-hidden">Theme</span></summary>
                        <div class="util-panel">
                            <label for="palette-select">Theme</label>
                            @include('anvil-ui::partials.palette-select', ['id' => 'palette-select', 'omarchyOption' => $omarchyOption])
                        </div>
                    </details>
                    <button type="button" class="icon-button" data-theme-toggle aria-label="{{ $toggleLabel }}" @disabled($appearance->lockedMode !== null)>{{ Icon::svg('mode') }}<span class="visually-hidden">Mode: <span data-theme-label>{{ ucfirst($modeNow) }}</span></span></button>
                    @auth
                        @if (($appLock ?? null) !== null)
                            <form method="post" action="{{ $appLock['lockNow'] }}" class="lock-now">
                                @csrf
                                <button type="submit" class="icon-button">{{ Icon::svg('lock') }}<span class="visually-hidden">Lock now</span></button>
                            </form>
                        @endif
                        <form method="post" action="{{ route('logout') }}" class="sign-out">
                            @csrf
                            <button type="submit" class="icon-button">{{ Icon::svg('sign-out') }}<span class="visually-hidden">Sign out</span></button>
                        </form>
                    @endauth
                </div>
            </header>

            {{-- A landmark of its own: a line between the top line and the page would otherwise be in none. --}}
            @if ($statusNeedsAttention)
                <aside class="phone-alert" aria-label="Backups">
                    @include('anvil-ui::partials.sidebar-status', ['status' => $statusLine])
                </aside>
            @endif

            <main id="main" class="page-content" tabindex="-1">
                @if (($printLine ?? null) !== null)
                    <p class="print-only print-line">{{ $printLine }}</p>
                @endif
                {{-- The heading opens main (after the printed page's line), so the skip link lands on it. --}}
                <div class="topbar">
                    <div>
                        @hasSection('eyebrow')
                            <p class="eyebrow">@yield('eyebrow')</p>
                        @endif
                        <h1>@yield('heading', config('anvil.name'))</h1>
                    </div>
                    @hasSection('actions')
                        <div class="cluster">@yield('actions')</div>
                    @endif
                </div>

                @if (config('anvil.views.settings_navigation') !== null)
                    @include(config('anvil.views.settings_navigation'))
                @endif
                @if (($pageNotice ?? null) !== null)
                    <div class="notice warning page-notice" role="status">
                        <strong>{{ $pageNotice }}</strong>
                    </div>
                @endif
                @yield('content')
            </main>
        </div>
    </div>

    {{-- For the page script that moves to the lock page when the time is up (no script: the next click finds the lock). --}}
    @if (($appLock ?? null) !== null)
        <span hidden data-app-lock data-lock-in="{{ $appLock['seconds'] }}" data-lock-status="{{ $appLock['status'] }}" data-lock-page="{{ $appLock['page'] }}"></span>
    @endif
@endsection
