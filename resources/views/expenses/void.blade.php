@extends('anvil-ui::layouts.app')

{{--
    The void of an expense, a vendor refund, a sales tax payment or a transfer (ExpenseVoidsController;
    mockups/books-0.8, BM153 to BM156), or of a bill, a payment of bills, a vendor credit or a refund of
    one (BillVoidsController).
      document       App\Models\Expense, App\Models\Transfer, or one of the four of bills
      facts          list of [term, words]: what is voided
      dated          the document's date
      noun           "expense", "refund", "sales tax payment", "transfer", "bill", "payment", "credit"
      action, back   where the answer is sent; the document's page
      date, reason   as typed
      key            the form's request key
      copies         whether "Void and copy" is offered (an expense, a bill, a payment, a credit)
      copy           whether it is what was asked for
      problems       App\Http\Books\Problems
      closedThrough  the lock date, or null
--}}

@use('App\Http\Books\Figures')

@php($name = $document->label())

@section('title', "Void {$name}")
@section('eyebrow', $name)
@section('heading', "Void {$name}")

@section('content')
    <p class="page-lead">A <span class="term">void</span> cancels a recorded {{ $noun }} by an entry that turns its lines around. {{ $name }} keeps its number and stays listed, marked void.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => "{$name} wasn't voided."])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'A void is dated after it.'])

        <form method="post" action="{{ $action }}" class="panel" novalidate aria-label="Void {{ $name }}">
            @csrf
            {{-- Enter in a field asks the question for what was asked for: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="copy" value="{{ $copy ? '1' : '0' }}" hidden tabindex="-1">{{ $copy ? 'Void and copy' : "Void {$name}" }}</button>
            <input type="hidden" name="key" value="{{ $key }}">
            <dl class="entry-facts">
                <div><dt>Date</dt><dd><time datetime="{{ $dated }}">{{ Figures::words($dated) }}</time></dd></div>
                @foreach ($facts as [$term, $words])
                    <div><dt>{{ $term }}</dt><dd>{{ $words }}</dd></div>
                @endforeach
                <div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $document->entry) }}">{{ $document->entry->number }}</a></dd></div>
                @includeWhen(in_array($noun, ['bill', 'expense'], true), 'recurring.partials.made-from')
            </dl>
            <div class="form-grid">
                <div class="field"><label for="v-date">Void date</label><input type="date" id="v-date" name="date" value="{{ $date }}" {!! $problems->attributesWithHelp('v-date') !!}><p class="help" id="v-date-help">On or after the {{ $noun }}'s date, and after the books' closed date.</p>@include('books.partials.field-error', ['id' => 'v-date'])</div>
                <div class="field span-all"><label for="v-reason">Reason</label><textarea id="v-reason" name="reason" rows="2" maxlength="500" {!! $problems->attributes('v-reason') !!}>{{ $reason }}</textarea>@include('books.partials.field-error', ['id' => 'v-reason'])</div>
            </div>
            @if ($copies || ($closedThrough !== null && $dated <= $closedThrough))
            <div class="void-notes stack">
                @if ($closedThrough !== null && $dated <= $closedThrough)
                    <div class="notice info" role="status"><strong>{{ $name }} is dated {{ Figures::words($dated) }}, in closed books.</strong> Its void is dated in open books, so the closed months keep their figures and the void counts in the month it is dated.@if ($copies) "Void and copy" dates the copy {{ in_array($noun, ['payment', 'credit'], true) ? 'in open books' : 'today' }} for the same reason.@endif</div>
                @endif
                @includeWhen(in_array($noun, ['bill', 'expense'], true), 'recurring.partials.void-note')
                @if ($copies)
                    <p>"Void and copy" does both in one step: the void, then the {{ $noun }} form filled from {{ $name }}, ready to correct. The copy is a new {{ $noun }} with a new number.</p>
                @endif
            </div>
            @endif
            <div class="cluster form-actions">
                @if ($copies)
                    <button type="submit" class="button {{ $copy ? 'primary' : 'secondary' }}" name="copy" value="1">Void and copy</button>
                @endif
                <button type="submit" class="button {{ $copy ? 'secondary' : 'primary' }}" name="copy" value="0">Void {{ $name }}</button>
                <a class="button secondary" href="{{ $back }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.</p>
        </form>
    </div>
@endsection
