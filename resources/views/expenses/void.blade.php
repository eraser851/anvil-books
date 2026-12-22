@extends('anvil-ui::layouts.app')

{{--
    The void of an expense, a vendor refund or a sales tax payment (ExpenseVoidsController;
    mockups/books-0.8, BM153 to BM156).
      expense        App\Models\Expense, with its contact, account and entry
      noun           "expense", "refund", "sales tax payment"
      date, reason   as typed
      key            the form's request key
      copies         whether "Void and copy" is offered (an expense)
      copy           whether it is what was asked for
      problems       App\Http\Books\Problems
      closedThrough  the lock date, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Models\Expense')

@php
    $name = $expense->label();
    $dated = Dates::plain((string) $expense->expense_date);
    $how = ExpenseWords::method($expense->method, $expense->reference);
@endphp

@section('title', "Void {$name}")
@section('eyebrow', $name)
@section('heading', "Void {$name}")

@section('content')
    <p class="page-lead">A <span class="term">void</span> cancels a recorded {{ $noun }} by an entry that turns its lines around. {{ $name }} keeps its number and stays listed, marked void.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => "{$name} wasn't voided."])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'A void is dated after it.'])

        <form method="post" action="{{ route('expenses.void.store', $expense) }}" class="panel" novalidate aria-label="Void {{ $name }}">
            @csrf
            {{-- Enter in a field asks the question for what was asked for: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="copy" value="{{ $copy ? '1' : '0' }}" hidden tabindex="-1">{{ $copy ? 'Void and copy' : "Void {$name}" }}</button>
            <input type="hidden" name="key" value="{{ $key }}">
            <dl class="entry-facts">
                <div><dt>Date</dt><dd><time datetime="{{ $dated }}">{{ Figures::words($dated) }}</time></dd></div>
                <div><dt>{{ $expense->kind === Expense::KIND_VENDOR_REFUND ? 'Paid into' : 'Paid from' }}</dt><dd>{{ ExpenseWords::account($expense->account) }}</dd></div>
                <div><dt>Vendor</dt><dd>{{ $expense->contact?->name ?? 'No vendor' }}</dd></div>
                @if ($how !== '')<div><dt>Method</dt><dd>{{ $how }}</dd></div>@endif
                <div><dt>Amount</dt><dd>{{ Settling::words($expense->amount_minor) }}</dd></div>
                <div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $expense->entry) }}">{{ $expense->entry->number }}</a></dd></div>
            </dl>
            <div class="form-grid">
                <div class="field"><label for="v-date">Void date</label><input type="date" id="v-date" name="date" value="{{ $date }}" {!! $problems->attributesWithHelp('v-date') !!}><p class="help" id="v-date-help">On or after the {{ $noun }}'s date, and after the books' closed date.</p>@include('books.partials.field-error', ['id' => 'v-date'])</div>
                <div class="field span-all"><label for="v-reason">Reason</label><textarea id="v-reason" name="reason" rows="2" maxlength="500" {!! $problems->attributes('v-reason') !!}>{{ $reason }}</textarea>@include('books.partials.field-error', ['id' => 'v-reason'])</div>
            </div>
            @if ($copies || ($closedThrough !== null && $dated <= $closedThrough))
            <div class="void-notes stack">
                @if ($closedThrough !== null && $dated <= $closedThrough)
                    <div class="notice info" role="status"><strong>{{ $name }} is dated {{ Figures::words($dated) }}, in closed books.</strong> Its void is dated in open books, so the closed months keep their figures and the void counts in the month it is dated.@if ($copies) "Void and copy" dates the copy today for the same reason.@endif</div>
                @endif
                @if ($copies)
                    <p>"Void and copy" does both in one step: the void, then the expense form filled from {{ $name }}, ready to correct. The copy is a new expense with a new number.</p>
                @endif
            </div>
            @endif
            <div class="cluster form-actions">
                @if ($copies)
                    <button type="submit" class="button {{ $copy ? 'primary' : 'secondary' }}" name="copy" value="1">Void and copy</button>
                @endif
                <button type="submit" class="button {{ $copy ? 'secondary' : 'primary' }}" name="copy" value="0">Void {{ $name }}</button>
                <a class="button secondary" href="{{ route('expenses.show', $expense) }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.</p>
        </form>
    </div>
@endsection
