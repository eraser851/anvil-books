@extends('anvil-ui::layouts.app')

{{--
    Sales › Customers before there is one (CustomersController@index; mockups/books-0.7,
    customers-empty).
      startDate  the invoicing start date, or null
--}}

@use('Anvil\Ui\Icon')

@section('title', 'Customers')
@section('heading', 'Sales')

@section('content')
    @include('invoicing.partials.tabs', ['current' => 'sales.customers'])
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        <section class="panel empty-state" aria-label="No customers yet">
            {{ Icon::svg('contacts') }}
            <p><strong>No customers yet</strong></p>
            <p>Add the people and businesses you bill. A customer can have its own payment terms, and can be marked tax-exempt with a note printed on every invoice.</p>
            @if (auth()->user()?->can('manage-sales') && auth()->user()?->can('manage-contacts'))
                <div class="cluster"><a class="button primary" href="{{ route('sales.customers.create') }}">Add a customer</a></div>
            @endif
        </section>
    </div>
@endsection
