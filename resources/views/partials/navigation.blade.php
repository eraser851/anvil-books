{{--
    The sidebar navigation of Anvil Books (the shared layout includes the view that
    config('anvil.views.navigation') names). Its lines keep the layout's
    indentation, so the page reads as it did when the navigation was part of it.
--}}
            <nav class="main-nav" aria-label="Main">
                <p class="nav-label">Workspace</p>
                <ul>
                    <li><a href="{{ route('home') }}" @if (request()->routeIs('home')) aria-current="page" @endif>Home</a></li>
                    @can('manage-general')
                        <li><a href="{{ route('general.edit') }}" @if (request()->routeIs('general.edit')) aria-current="page" @endif>General</a></li>
                    @endcan
                    @can('manage-security')
                        <li><a href="{{ route('security.edit') }}" @if (request()->routeIs('security.edit')) aria-current="page" @endif>Security</a></li>
                    @endcan
                    <li><a href="{{ route('appearance.edit') }}" @if (request()->routeIs('appearance.edit')) aria-current="page" @endif>Appearance</a></li>
                    @can('manage-branding')
                        <li><a href="{{ route('branding.edit') }}" @if (request()->routeIs('branding.edit')) aria-current="page" @endif>Branding</a></li>
                    @endcan
                    @can('manage-export')
                        <li><a href="{{ route('export.show') }}" @if (request()->routeIs('export.show')) aria-current="page" @endif>Export</a></li>
                    @endcan
                    @can('manage-backups')
                        <li><a href="{{ route('backups.show') }}" @if (request()->routeIs('backups.show')) aria-current="page" @endif>Backups</a></li>
                    @endcan
                    @can('manage-updates')
                        <li><a href="{{ route('updates.show') }}" @if (request()->routeIs('updates.show')) aria-current="page" @endif>Updates</a></li>
                    @endcan
                    @if (config('anvil.design_page'))
                        <li><a href="{{ route('design') }}" @if (request()->routeIs('design')) aria-current="page" @endif>Design system</a></li>
                    @endif
                    <li><a href="{{ route('about.show') }}" @if (request()->routeIs('about.show')) aria-current="page" @endif>About</a></li>
                </ul>
            </nav>
