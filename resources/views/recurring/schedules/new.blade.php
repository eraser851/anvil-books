@extends('anvil-ui::layouts.app')

{{--
    What "New schedule" opens: the four empty forms (as mockups/books-0.12, recurring-empty, lists them).
--}}

@section('title', 'New schedule')
@section('eyebrow', 'Recurring')
@section('heading', 'New schedule')

@section('content')
    <p class="page-lead">The quickest way is to open a bill, an expense, an invoice or a journal entry you recorded before and choose "Repeat this".</p>
    <div class="stack-lg">
        @include('recurring.partials.kinds', ['title' => 'Start from an empty form'])
    </div>
@endsection
