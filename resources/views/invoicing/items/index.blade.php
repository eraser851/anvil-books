@extends('anvil-ui::layouts.app')

{{--
    Sales › Items (ItemsController@index; mockups/books-0.7, items).
      items      every item, by name
      accounts   account id => LedgerAccount
      startDate  the invoicing start date, or null
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')

@section('title', 'Items')
@section('heading', 'Sales')
@section('actions')
    @can('manage-sales')
        <a class="button primary" href="{{ route('sales.items.create') }}">Add an item</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">An <span class="term">item</span> is something you sell, saved so a line can be filled in one choice. A line keeps its own copy, so changing an item changes no invoice.</p>
    @include('invoicing.partials.tabs', ['current' => 'sales.items'])
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        <section class="panel" aria-labelledby="it-list">
            <div class="panel-heading"><div><h2 id="it-list">{{ Figures::count($items->count(), 'item', 'items') }}</h2></div></div>
            <table class="amount-table rtable">
                <caption class="visually-hidden">Items</caption>
                <thead><tr><th scope="col">Name</th><th scope="col">Description</th><th scope="col" class="num">Unit price</th><th scope="col">Income account</th><th scope="col">Taxable</th></tr></thead>
                <tbody>
                    @foreach ($items as $item)
                        @php($account = $accounts->get($item->account_id))
                        <tr>
                            <td class="lead">@can('manage-sales')<a href="{{ route('sales.items.edit', $item) }}">{{ $item->name }}</a>@else{{ $item->name }}@endcan @if ($item->retired_at !== null)<span class="chip warn">Retired</span>@endif</td>
                            <td class="full" data-label="Description">{{ $item->description }}</td>
                            <td class="num main-amount" data-label="Unit price">@if ((int) $item->unit_price_minor === 0)<span class="muted-cell">Priced each time</span>@else{{ Money::ofMinor((int) $item->unit_price_minor)->plain() }}@endif</td>
                            <td data-label="Account">@if ($account !== null)<span class="code">{{ $account->code }}</span> {{ $account->name }}@endif</td>
                            <td data-label="Taxable"><span class="{{ $item->taxable ? 'chip accent' : 'chip' }}">{{ $item->taxable ? 'Taxable' : 'Not taxable' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p class="sign-rule">"Priced each time": the price is typed on the line. Lines can also be typed without an item. A retired item is kept for the invoices that used it and is not offered on new lines.</p>
        </section>
    </div>
@endsection
