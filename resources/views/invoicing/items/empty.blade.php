@extends('anvil-ui::layouts.app')

{{--
    Sales › Items before there is one (ItemsController@index; mockups/books-0.7, items-empty).
      startDate  the invoicing start date, or null
--}}

@use('Anvil\Ui\Icon')

@section('title', 'Items')
@section('heading', 'Sales')
@section('actions')
    @can('manage-sales')
        <a class="button primary" href="{{ route('sales.items.create') }}">Add an item</a>
    @endcan
@endsection

@section('content')
    @include('invoicing.partials.tabs', ['current' => 'sales.items'])
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        <section class="panel empty-state" aria-label="No items yet: lines can be typed">
            {{ Icon::svg('accounts') }}
            <p><strong>No items yet: lines can be typed</strong></p>
            <p>Items save typing: a name, a description, a price, the income account and whether it is taxable. Without them, each line of an invoice is typed with its account and taxable choice.</p>
            @can('manage-sales')
                <div class="cluster"><a class="button primary" href="{{ route('sales.items.create') }}">Add an item</a></div>
            @endcan
        </section>
    </div>
@endsection
