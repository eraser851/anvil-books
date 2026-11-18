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
                      text, and optionally link and href, and tone (warning or danger) for the link;
      $printLine      one small line at the top of a printed page (whose page it is and when
                      it was printed), or null. It is not shown on a screen;
      $appLock        while the app lock is on: lockNow (the address "Lock now" posts to),
                      seconds (left before the lock), status and page (the addresses the
                      page script asks and goes to); or null when the lock is off;
      $pageNotice     one sentence to show above the page once (a form held while the app
                      was locked), or null.

    Up to 1050 px the sidebar is a block above the page. There the footer (Theme, Mode,
    Sign out) is not shown; the same controls are in one menu beside the name, "Theme and
    account": a plain <details>, so it opens and closes without JavaScript, in place. The
    page links stay in sight. The quiet line is inside the menu, unless it has a tone (a
    backup that failed or is overdue): then it stays in sight, one line under the links.
    Above 1050 px the menu is not shown and nothing changes. See shell.css.
--}}

@use('Anvil\Ui\Omarchy')
@use('Anvil\Ui\Palettes')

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

            @php
                $omarchyOption = Omarchy::offered() ? ($appearance->omarchy ?? Omarchy::current()) : null;
                $toggleLabel = 'Color mode: '.($appearance->lockedMode ?? $appearance->mode).'.';

                if ($appearance->lockedMode !== null) {
                    $toggleLabel .= ' '.($appearance->palette === Palettes::OMARCHY ? 'Your Omarchy theme decides light or dark.' : Palettes::label($appearance->palette).' is dark only.');
                }

                // A line with a tone asks for something (a backup failed, or is overdue).
                $statusLine = $sidebarStatus ?? null;
                $statusNeedsAttention = $statusLine !== null && ($statusLine['tone'] ?? null) !== null;
            @endphp

            {{-- The phone's menu (up to 1050 px; see the note at the top). A second copy of the footer's controls. --}}
            <details class="phone-menu">
                <summary>Theme and account</summary>
                <div class="phone-menu-panel">
                    @if ($statusLine !== null && ! $statusNeedsAttention)
                        @include('anvil-ui::partials.sidebar-status', ['status' => $statusLine])
                    @endif
                    <div>
                        <label for="palette-select-phone">Theme</label>
                        @include('anvil-ui::partials.palette-select', ['id' => 'palette-select-phone', 'omarchyOption' => $omarchyOption])
                    </div>
                    <button type="button" class="phone-menu-mode" data-theme-toggle aria-label="{{ $toggleLabel }}" @disabled($appearance->lockedMode !== null)>
                        Mode: <span data-theme-label>{{ ucfirst($appearance->lockedMode ?? $appearance->mode) }}</span>
                    </button>
                    @auth
                        @if (($appLock ?? null) !== null)
                            <form method="post" action="{{ $appLock['lockNow'] }}">
                                @csrf
                                <button type="submit">Lock now</button>
                            </form>
                        @endif
                        <form method="post" action="{{ route('logout') }}">
                            @csrf
                            <p class="signed-in">Signed in as {{ auth()->user()->name }}</p>
                            <button type="submit">Sign out</button>
                        </form>
                    @endauth
                </div>
            </details>

            @include(config('anvil.views.navigation'))

            @if ($statusNeedsAttention)
                @include('anvil-ui::partials.sidebar-status', ['status' => $statusLine, 'alert' => true])
            @endif

            <div class="sidebar-footer">
                @if ($statusLine !== null)
                    @include('anvil-ui::partials.sidebar-status', ['status' => $statusLine])
                @endif

                <label for="palette-select">Theme</label>
                @include('anvil-ui::partials.palette-select', ['id' => 'palette-select', 'omarchyOption' => $omarchyOption])
                <button type="button" data-theme-toggle aria-label="{{ $toggleLabel }}" @disabled($appearance->lockedMode !== null)>
                    Mode: <span data-theme-label>{{ ucfirst($appearance->lockedMode ?? $appearance->mode) }}</span>
                </button>

                @auth
                    @if (($appLock ?? null) !== null)
                        <form method="post" action="{{ $appLock['lockNow'] }}">
                            @csrf
                            <button type="submit">Lock now</button>
                        </form>
                    @endif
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
                @if (($printLine ?? null) !== null)
                    <p class="print-only print-line">{{ $printLine }}</p>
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
