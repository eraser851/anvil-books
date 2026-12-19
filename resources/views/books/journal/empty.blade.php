@extends('anvil-ui::layouts.app')

{{-- The journal before anything is posted (mockups/books-0.6, journal-empty). --}}

@use('Anvil\Ui\Icon')

@section('title', 'Journal')
@section('heading', 'Journal')
@section('actions')
    @can('post-entries')
        <a class="button primary" href="{{ route('journal.create') }}">New journal entry</a>
    @endcan
@endsection

@section('content')
    @include('books.journal.tabs', ['current' => 'entries'])
    <section class="panel empty-state" aria-label="No entries yet">
        {{ Icon::svg('journal') }}
        <p><strong>No entries yet</strong></p>
        <p>Posted entries are listed here by date. Start with your opening balances, or write a journal entry.</p>
        <div class="cluster"><a class="button primary" href="{{ route('opening') }}">Opening balances</a>@can('post-entries')<a class="button secondary" href="{{ route('journal.create') }}">New journal entry</a>@endcan</div>
    </section>
@endsection
