@extends('anvil-ui::layouts.app')

{{-- Contacts before there is one (mockups/books-0.6, contacts-empty). --}}

@use('Anvil\Ui\Icon')

@section('title', 'Contacts')
@section('heading', 'Contacts')

@section('content')
    <section class="panel empty-state" aria-label="No contacts yet">
        {{ Icon::svg('contacts') }}
        <p><strong>No contacts yet</strong></p>
        <p>Add your customers and vendors. A line on receivables or payables must name one.</p>
        @can('manage-contacts')
            <div class="cluster"><a class="button primary" href="{{ route('contacts.create') }}">Add a contact</a></div>
        @endcan
    </section>
@endsection
