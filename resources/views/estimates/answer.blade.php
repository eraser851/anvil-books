@extends('anvil-ui::layouts.app')

{{--
    Recording the answer to an estimate (EstimateAnswersController; mockups/books-0.13, answer).
      estimate  App\Models\Estimate
      typed     answer, date, note: as typed
      key       the form's request key
      problems  App\Http\Books\Problems
--}}

@use('App\Estimates\EstimateAnswers')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $date = Dates::plain((string) $estimate->estimate_date);
    $goodUntil = $estimate->good_until === null ? null : Dates::plain((string) $estimate->good_until);
    $choices = [
        'accepted' => ['Accepted', 'The customer wants the work.'],
        'declined' => ['Declined', 'The customer said no. It can\'t be invoiced while this answer stands.'],
        'withdrawn' => ['Withdrawn', 'You take the offer back. It can\'t be invoiced while this answer stands.'],
    ];
@endphp

@section('title', 'Record an answer to '.$estimate->number)
@section('eyebrow', 'Estimate '.$estimate->number)
@section('heading', 'Record an answer')

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The answer wasn\'t recorded.'])

        <section class="panel" aria-labelledby="an-what">
            <h2 id="an-what" class="visually-hidden">The estimate and its answer</h2>
            <dl class="entry-facts">
                <div><dt>For</dt><dd>{{ $estimate->to_name }}</dd></div>
                <div><dt>Estimate date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>Good until</dt><dd>@if ($goodUntil !== null)<time datetime="{{ $goodUntil }}">{{ Figures::words($goodUntil) }}</time>@else Not given @endif</dd></div>
                <div><dt>Total</dt><dd>{{ $estimate->total()->format() }}</dd></div>
            </dl>
            <form method="post" action="{{ route('sales.estimates.answer.store', $estimate) }}" class="stack-lg" novalidate aria-label="The answer">
                @csrf
                <input type="hidden" name="key" value="{{ $key }}">
                <fieldset><legend class="field-label">Answer</legend><div class="choice-stack">
                    @foreach ($choices as $value => [$label, $help])
                        <label class="choice"><input type="radio" name="answer" value="{{ $value }}" @if ($loop->first) id="an-answer" @endif @checked($typed['answer'] === $value) {!! $problems->attributes('an-answer') !!}><span>{{ $label }} <span class="help">{{ $help }}</span></span></label>
                    @endforeach
                </div>@include('books.partials.field-error', ['id' => 'an-answer'])</fieldset>
                <div class="doc-head">
                    <div class="field"><label for="an-date">Date of the answer</label><input type="date" id="an-date" name="date" value="{{ $typed['date'] }}" {!! $problems->attributesWithHelp('an-date') !!}><p class="help" id="an-date-help">Not before the estimate's date.</p>@include('books.partials.field-error', ['id' => 'an-date'])</div>
                    <div class="field span-2"><label for="an-note">Note</label><input id="an-note" name="note" autocomplete="off" maxlength="{{ EstimateAnswers::NOTE_LIMIT }}" value="{{ $typed['note'] }}" {!! $problems->attributesWithHelp('an-note') !!}><p class="help" id="an-note-help">Optional, for you only: how the answer came, for example.</p>@include('books.partials.field-error', ['id' => 'an-note'])</div>
                </div>
                <ul class="defs">
                    <li>Nothing goes into the books, and the customer is not told.</li>
                    <li>A later answer can be recorded over this one. Both are kept.</li>
                </ul>
                <div class="cluster form-actions"><button type="submit" class="button primary">Record the answer</button><a class="button secondary" href="{{ route('sales.estimates.show', $estimate) }}">Back to {{ $estimate->number }}</a></div>
            </form>
        </section>
    </div>
@endsection
