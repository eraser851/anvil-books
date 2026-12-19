@extends('anvil-ui::layouts.app')

{{-- Any report before anything is posted (mockups/books-0.6, trial-balance-empty). tab: the report asked for. --}}

@use('Anvil\Ui\Icon')

@section('title', 'Reports')
@section('heading', 'Reports')

@section('content')
    @include('books.reports.top')
    <section class="panel empty-state" aria-label="Nothing posted yet">
        {{ Icon::svg('reports') }}
        <p><strong>Nothing posted yet</strong></p>
        <p>The reports fill in as entries are posted. Start with your opening balances.</p>
        <div class="cluster"><a class="button primary" href="{{ route('opening') }}">Opening balances</a></div>
    </section>
@endsection
