@extends('anvil-ui::layouts.app')

{{-- Close the books with nothing closed yet (CloseController@index; mockups/books-0.6, close-empty). --}}

@use('Anvil\Ui\Icon')

@section('title', 'Close the books')
@section('heading', 'Close the books')

@section('content')
    <p class="page-lead">Closing sets the <span class="term">lock date</span>: nothing dated on or before it can be posted or reversed into. An old mistake is corrected by an entry dated after it.</p>
    <div class="stack-lg">
        @include('books.close.notices')
        <section class="panel empty-state" aria-label="Nothing closed yet">
            {{ Icon::svg('lock') }}
            <p><strong>Nothing closed yet</strong></p>
            <p>Every date is open. Close through a month end once its entries are in and checked, and close the year after its checklist.</p>
        </section>
        @can('close-books')
            @include('books.close.month-form', ['id' => 'close-first-through'])
        @endcan
        @include('books.close.bank')
    </div>
@endsection
