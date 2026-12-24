{{--
    The tabs of Bank (mockups/books-0.9, answer 10): those whose pages are built. The list is
    App\Http\Banking\BankPages::TABS; a new tab is one line there.
      current  the route name of the tab this page belongs to
--}}
@use('App\Http\Banking\BankPages')
<nav class="subnav bank-tabs" aria-label="Bank"><ul class="tabs">
    @foreach (BankPages::TABS as $tabRoute => $tabLabel)
        <li><a href="{{ route($tabRoute) }}" @if ($current === $tabRoute) aria-current="page" @endif>{{ $tabLabel }}</a></li>
    @endforeach
</ul></nav>
