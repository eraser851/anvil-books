@extends('anvil-ui::layouts.app')

{{-- Sales › Estimates before any estimate (EstimatesController@index; mockups/books-0.13, estimates-empty). --}}

@use('App\Support\BooksIcons')

@section('title', 'Estimates')
@section('heading', 'Sales')

@section('content')
    @include('invoicing.partials.tabs', ['current' => 'sales.estimates'])
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        <section class="panel empty-state" aria-label="No estimates yet">
            {{ BooksIcons::svg('sales') }}
            <p><strong>No estimates yet</strong></p>
            <p>Write an offer for work that is not done yet. A draft can be changed or discarded; it takes its number only when you issue it. An estimate puts nothing in the books. When the customer says yes, its lines are copied to an invoice.</p>
            @can('manage-sales')
                <div class="cluster"><a class="button primary" href="{{ route('sales.estimates.drafts.create') }}">New estimate</a></div>
            @endcan
        </section>
    </div>
@endsection
