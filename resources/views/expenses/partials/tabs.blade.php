{{--
    The tabs of Expenses (mockups/books-0.8): Expenses, Vendors, Transfers, Year totals. A tab is
    drawn only when its page exists.
      current  the route name of the tab this page belongs to
--}}
@php
    $expenseTabs = ['expenses' => 'Expenses', 'expenses.vendors' => 'Vendors', 'expenses.transfers' => 'Transfers', 'expenses.totals' => 'Year totals'];
@endphp
<nav class="subnav" aria-label="Expenses"><ul class="tabs">
    @foreach ($expenseTabs as $tabRoute => $tabLabel)
        @if (\Illuminate\Support\Facades\Route::has($tabRoute))
            <li><a href="{{ route($tabRoute) }}" @if ($current === $tabRoute) aria-current="page" @endif>{{ $tabLabel }}</a></li>
        @endif
    @endforeach
</ul></nav>
