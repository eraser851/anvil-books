@extends('anvil-ui::layouts.app')

{{--
    Sales › Sales tax: the rates (SalesTaxController@index; mockups/books-0.7, sales-tax and
    sales-tax-empty).
      rates      rate, starts_on, until: earliest first
      startDate  the invoicing start date, or null
--}}

@use('App\Support\BooksIcons')

@section('title', 'Sales tax')
@section('heading', 'Sales')
@section('actions')
    @if ($rates !== [])
        @can('manage-sales')
            <a class="button secondary" href="{{ route('sales.tax.create') }}">Add a rate</a>
        @endcan
    @endif
@endsection

@section('content')
    <p class="page-lead">The rate you charge, with the date each rate starts.</p>
    @include('invoicing.partials.tabs', ['current' => 'sales.tax'])
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @if (session('refused'))
            <div class="notice danger" role="alert"><strong>The rate wasn't removed.</strong> {{ session('refused') }}</div>
        @endif

        @if ($rates === [])
            <section class="panel empty-state" aria-label="No sales tax rate set">
                {{ BooksIcons::svg('sales') }}
                <p><strong>No sales tax rate set</strong></p>
                <p>If you charge sales tax, add the rate and the date it starts. Without a rate, the Taxable choice is not shown on lines and no tax is charged.</p>
                @can('manage-sales')
                    <div class="cluster"><a class="button primary" href="{{ route('sales.tax.create') }}">Add a rate</a></div>
                @endcan
            </section>
        @else
            <section class="panel" aria-labelledby="tx-rates">
                <div class="panel-heading"><div><p class="eyebrow">One rate at a time</p><h2 id="tx-rates">Sales tax rates</h2></div></div>
                @include('invoicing.tax.partials.rates', ['rates' => $rates, 'removing' => auth()->user()?->can('manage-sales') ?? false])
                <p class="sign-rule">An invoice uses the rate in force on its issue date and keeps its own copy. A rate an invoice was issued at can't be removed or changed; a new rate from a later date replaces it.</p>
            </section>
        @endif

        <section class="panel" aria-labelledby="tx-not">
            <div class="panel-heading"><div><p class="eyebrow">What Anvil Books does not do</p><h2 id="tx-not">About sales tax</h2></div></div>
            <p>Anvil works out sales tax at the rate you enter, on the lines you mark taxable, for customers you have not marked exempt. Whether that is right for your sales is for your state's rules or your accountant.</p>
            <p>Anvil Books does not know which of your sales are taxable and does not look up rates. It handles one rate at a time: not tax by the customer's location, several jurisdictions, prices that include tax, use tax, tax on shipping, or tax recovered on bad debts. It does not prepare, file or check a return. Paying the tax over is a journal entry. Nothing here is tax advice.</p>
        </section>
    </div>
@endsection
