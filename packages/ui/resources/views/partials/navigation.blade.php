{{--
    The navigation the shared layout shows when the application names none
    (config('anvil.views.navigation')): the home page and Settings > Appearance.
    An application lists its own pages in a view of its own.
--}}
            <nav class="main-nav" aria-label="Main">
                <ul>
                    <li><a href="{{ route('home') }}" @if (request()->routeIs('home')) aria-current="page" @endif>Home</a></li>
                    <li><a href="{{ route('appearance.edit') }}" @if (request()->routeIs('appearance.edit')) aria-current="page" @endif>Appearance</a></li>
                </ul>
            </nav>
