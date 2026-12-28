@extends('anvil-ui::layouts.app')

{{--
    A void, or the undo of a write-off (VoidsController; mockups/books-0.7: invoice-void-form,
    invoice-void-copy, invoice-void-refused-cn, invoice-void-refused-wo, payment-void-form,
    payment-void-refused; a credit note's and a refund's void and a write-off's undo are drawn
    the same way, NOTES.md section 5).
      subject        App\Http\Sales\VoidSubject
      date, reason   as typed
      key            the form's request key
      copy           whether "Void and copy to a new draft" was asked for
      problems       App\Http\Books\Problems
      figures        list of [term, cents, total]: what the void does to the credit or balance
      figuresOn      the date of the figures
      closedThrough  the lock date, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $undo = $subject->undo === 'undo';
    $inClosedBooks = $closedThrough !== null && $subject->date <= $closedThrough;
@endphp

@section('title', $subject->title)
@section('eyebrow', $subject->eyebrow)
@section('heading', $subject->title)

@section('content')
    <p class="page-lead">{{ $subject->lead }}</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => $subject->notDone])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => $undo ? 'An undo is dated after it.' : 'A void is dated after it.'])

        <form method="post" action="{{ $subject->store }}" class="panel" novalidate aria-label="{{ $subject->title }}">
            @csrf
            {{-- Enter in a field checks the form: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="step" value="check" hidden tabindex="-1">{{ $subject->button }}</button>
            <input type="hidden" name="key" value="{{ $key }}">
            <dl class="entry-facts">
                @foreach ($subject->facts as [$term, $words, $datetime])
                    <div><dt>{{ $term }}</dt><dd>@if ($datetime !== null)<time datetime="{{ $datetime }}">{{ $words }}</time>@else{{ $words }}@endif</dd></div>
                @endforeach
            </dl>
            <div class="form-grid">
                <div class="field"><label for="v-date">{{ $undo ? 'Undo date' : 'Void date' }}</label><input type="date" id="v-date" name="date" value="{{ $date }}" {!! $problems->attributesWithHelp('v-date') !!}><p class="help" id="v-date-help">On or after the {{ $undo ? 'write-off\'s' : 'document\'s' }} date and anything applied to or from it, and after the books' closed date.</p>@include('books.partials.field-error', ['id' => 'v-date'])</div>
                <div class="field span-all"><label for="v-reason">Reason</label><textarea id="v-reason" name="reason" rows="2" maxlength="500" {!! $problems->attributes('v-reason') !!}>{{ $reason }}</textarea>@include('books.partials.field-error', ['id' => 'v-reason'])</div>
            </div>
            @if ($inClosedBooks)
                <div class="notice info" role="status"><strong>{{ ucfirst($subject->name) }} is dated {{ Figures::words($subject->date) }}, in closed books.</strong> Its {{ $undo ? 'undo' : 'void' }} is dated in open books, so the closed months keep their figures and the {{ $undo ? 'undo' : 'void' }} counts in the month it is dated.</div>
            @endif
            @includeWhen($subject->type === App\Invoicing\DocumentVoids::INVOICE, 'recurring.partials.void-note', ['document' => App\Models\Invoice::query()->find($subject->id)])
            <dl class="figure-rows doc-totals">
                @foreach ($figures as [$term, $minor, $total])
                    <div @if ($total) class="total-fig" @endif><dt>{{ $term }}</dt><dd>{{ Settling::plain($minor) }}</dd></div>
                @endforeach
            </dl>
            <p class="server-note">On <time datetime="{{ $figuresOn }}">{{ Figures::words($figuresOn) }}</time>.</p>
            @if ($subject->copies)
                <p>"Void and copy to a new draft" does both in one step: the void, then a draft with the same customer and lines, ready to correct. The draft takes a new number when it is issued.</p>
            @endif
            <div class="cluster form-actions">
                @if ($subject->copies && $copy)
                    <button type="submit" class="button primary" name="copy" value="1">Void and copy to a new draft</button>
                    <button type="submit" class="button secondary" name="copy" value="0">{{ $subject->button }}</button>
                @elseif ($subject->copies)
                    <button type="submit" class="button primary" name="copy" value="0">{{ $subject->button }}</button>
                    <button type="submit" class="button secondary" name="copy" value="1">Void and copy to a new draft</button>
                @else
                    <button type="submit" class="button primary">{{ $subject->button }}</button>
                @endif
                <a class="button secondary" href="{{ $subject->page }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.</p>
        </form>
    </div>
@endsection
