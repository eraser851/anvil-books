{{--
    The list of Settings pages, at the top of every Settings page (the shared layout
    includes the view that config('anvil.views.settings_navigation') names on every
    page; this one draws itself on a Settings page only). The pages this person may
    open, in the mockups' order, the current one marked (App\Support\Navigation).
--}}
@inject('navigation', 'App\Support\Navigation')
@if ($navigation->onSettingsPage())
    <nav class="on-this-page settings-nav" aria-label="Settings">
        <ul>
            @foreach ($navigation->settingsPages() as $page)
                <li><a href="{{ route($page['route']) }}" @if ($page['current']) aria-current="page" @endif>{{ $page['label'] }}</a></li>
            @endforeach
        </ul>
    </nav>
@endif
