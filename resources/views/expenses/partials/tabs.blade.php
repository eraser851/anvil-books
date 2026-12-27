{{--
    The tabs of Expenses (mockups/books-0.8 and 0.11): Expenses, Bills, What you owe, Vendors, Transfers, Year totals.
      current  the route name of the tab this page belongs to
--}}
@php
    $expenseTabs = ['expenses' => 'Expenses', 'expenses.bills' => 'Bills', 'expenses.owed' => 'What you owe', 'expenses.vendors' => 'Vendors', 'expenses.transfers' => 'Transfers', 'expenses.totals' => 'Year totals'];
@endphp
<nav class="subnav" aria-label="Expenses"><ul class="tabs">
    @foreach ($expenseTabs as $tabRoute => $tabLabel)
        <li><a href="{{ route($tabRoute) }}" @if ($current === $tabRoute) aria-current="page" @endif>{{ $tabLabel }}</a></li>
    @endforeach
</ul></nav>
