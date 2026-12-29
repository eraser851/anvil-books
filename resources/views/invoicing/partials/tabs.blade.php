{{--
    The tabs of Sales (mockups/books-0.7 and books-0.13): Invoices, Estimates, Customers, Receivables, Items, Sales tax.
    A tab is drawn only when its page exists.
      current  the route name of the tab this page belongs to
--}}
@php
    $salesTabs = ['sales' => 'Invoices', 'sales.estimates' => 'Estimates', 'sales.customers' => 'Customers', 'sales.receivables' => 'Receivables', 'sales.items' => 'Items', 'sales.tax' => 'Sales tax'];
@endphp
<nav class="subnav" aria-label="Sales"><ul class="tabs">
    @foreach ($salesTabs as $tabRoute => $tabLabel)
        @if (\Illuminate\Support\Facades\Route::has($tabRoute))
            <li><a href="{{ route($tabRoute) }}" @if ($current === $tabRoute) aria-current="page" @endif>{{ $tabLabel }}</a></li>
        @endif
    @endforeach
</ul></nav>
