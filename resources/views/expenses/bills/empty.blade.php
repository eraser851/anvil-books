@extends('anvil-ui::layouts.app')

{{--
    Bills before the first one (BillsController@index; mockups/books-0.11, BM274, bills-empty).
      startDate  the start date for bills, or null
--}}

@use('App\Support\BooksIcons')

@section('title', 'Bills')
@section('heading', 'Expenses')

@section('content')
    <p class="page-lead">Bills are what vendors ask you to pay later. Each is recorded when it comes, and paid when you pay it.</p>
    @include('expenses.partials.tabs', ['current' => 'expenses.bills'])
    <div class="stack-lg">
        @include('recurring.partials.due-line', ['kind' => 'bill'])
        @include('expenses.bills.start-note')
        <section class="panel empty-state" aria-label="No bills yet">
            {{ BooksIcons::svg('expenses') }}
            <p><strong>No bills yet</strong></p>
            <p>A bill is recorded on the day it is dated, so the cost counts in the right month and what you owe is known before you pay. Something you pay for on the spot is an expense, not a bill.</p>
            @can('record-expenses')
                <div class="cluster">@if ($startDate === null)<a class="button primary" href="{{ route('bills-settings.edit') }}">Set the start date</a>@else<a class="button primary" href="{{ route('expenses.bills.create') }}">New bill</a>@endif<a class="button secondary" href="{{ route('expenses') }}">Expenses</a></div>
            @endcan
        </section>
    </div>
@endsection
