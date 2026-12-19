{{--
    The rail of Anvil Books (the shared layout includes the view that
    config('anvil.views.navigation') names, in the rail and again in the phone's
    menu): one flat list of the destinations whose pages exist, then Settings
    pinned at the foot (App\Support\Navigation). Its lines keep the layout's
    indentation.
--}}
@inject('navigation', 'App\Support\Navigation')
@use('App\Support\BooksIcons')
            <nav class="main-nav" aria-label="Main">
                <ul>
                    @foreach ($navigation->destinations() as $item)
                        <li><a href="{{ route($item['route']) }}" @if ($item['current']) aria-current="page" @endif><span class="nav-glyph">{{ BooksIcons::svg($item['icon']) }}</span><span>{{ $item['label'] }}</span></a></li>
                    @endforeach
                </ul>
                @php($settings = $navigation->settings())
                <ul class="nav-secondary">
                    <li><a href="{{ route($settings['route']) }}" @if ($settings['current']) aria-current="page" @endif><span class="nav-glyph">{{ BooksIcons::svg($settings['icon']) }}</span><span>{{ $settings['label'] }}</span></a></li>
                </ul>
            </nav>
