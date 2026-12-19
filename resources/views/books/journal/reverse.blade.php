@extends('anvil-ui::layouts.app')

{{--
    Reversing a posted entry (EntryController@reverseForm and @reverse; mockups/books-0.6,
    reverse and reverse-closed).
      entry          App\Models\LedgerEntry
      date, memo     the reversal's date and memo as typed
      problems       App\Http\Books\Problems
      closedThrough  the lock date, or null
      lines          the entry's lines, turned around
--}}

@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php($original = Dates::plain($entry->entry_date))

@section('title', 'Reverse '.$entry->number)
@section('eyebrow', 'Journal')
@section('heading', 'Reverse '.$entry->number)

@section('content')
    <p class="page-lead">A <span class="term">reversal</span> is a new entry with every line of {{ $entry->number }} turned around. It cancels {{ $entry->number }} without changing it; {{ $entry->number }} stays as posted and is marked "Reversed by".</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'Nothing was reversed.'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'An entry dated in closed books can still be reversed, by a reversal dated after it.'])

        <form method="post" action="{{ route('journal.reverse.store', $entry) }}" class="panel" novalidate aria-label="Reverse {{ $entry->number }}">
            @csrf
            <div class="entry-head">
                <div class="field"><label for="rev-date">Date of the reversal</label><input type="date" id="rev-date" name="date" value="{{ $date }}" aria-describedby="rev-date-help{{ $problems->field('rev-date') !== null ? ' rev-date-error' : '' }}" @if ($problems->field('rev-date') !== null) aria-invalid="true" @endif><p class="help" id="rev-date-help">On or after {{ Figures::words($original) }}@if ($closedThrough !== null), and after {{ Figures::words($closedThrough) }}@endif.</p>@include('books.partials.field-error', ['id' => 'rev-date'])</div>
                <div class="field"><label for="rev-memo">Memo</label><textarea id="rev-memo" name="memo" rows="2" maxlength="500">{{ $memo }}</textarea></div>
            </div>
            <h2 class="visually-hidden">The reversal's lines</h2>
            @include('books.journal.lines-table', ['caption' => $entry->number.' turned around'])
            <p class="sign-rule">The reversal takes the next journal number when it posts. "Reverse and copy to a new draft" also opens a draft with {{ $entry->number }}'s lines as they were, to correct and post.</p>
            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="copy" value="1">Reverse and copy to a new draft</button>
                <button type="submit" class="button secondary">Reverse</button>
                <a class="button secondary" href="{{ route('journal.entry', $entry) }}">Cancel</a>
            </div>
        </form>
    </div>
@endsection
