@extends('anvil-ui::layouts.app')

{{--
    Sales before any invoice (InvoicesController@index; mockups/books-0.7, invoices-empty).
      startDate  the invoicing start date, or null
--}}

@use('App\Support\BooksIcons')

@section('title', 'Sales')
@section('heading', 'Sales')

@section('content')
    @include('invoicing.partials.tabs', ['current' => 'sales'])
    <div class="stack-lg">
        @include('recurring.partials.due-line', ['kind' => 'invoice'])
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        <section class="panel empty-state" aria-label="No invoices yet">
            {{ BooksIcons::svg('sales') }}
            <p><strong>No invoices yet</strong></p>
            <p>Write your first invoice. A draft can be changed or discarded; it takes its number and goes into the books only when you issue it. Invoices from before you started here are entered as carried-in items.</p>
            @can('manage-sales')
                <div class="cluster"><a class="button primary" href="{{ route('sales.drafts.create') }}">New invoice</a><a class="button secondary" href="{{ route('invoicing-settings.carry-in') }}">Carry in open invoices</a></div>
            @endcan
        </section>
    </div>
@endsection
