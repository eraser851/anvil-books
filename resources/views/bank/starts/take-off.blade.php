@extends('anvil-ui::layouts.app')

{{--
    Taking a bank start off (BankStartsController; no sheet draws it): what it does, an optional reason,
    and one button; or why it can't be done now.
      start, account   what it is about
      reason           as typed
      stays            whether something stands in the way
      problems         App\Http\Books\Problems
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Controllers\Banking\BankStartsController')
@use('App\Ledger\Dates')

@php
    $name = BankPages::account($account);
    $date = Dates::plain($start->start_date);
@endphp

@section('title', "Take the bank start off {$name}?")
@section('eyebrow', 'Bank start')
@section('heading', "Take the bank start off {$name}?")

@section('content')
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => $stays ? 'The start cannot be taken off now.' : 'The start wasn\'t taken off.'])
        <form method="post" action="{{ route('bank.starts.take-off.store', $start) }}" class="panel" novalidate aria-label="Take the bank start off">
            @csrf
            <dl class="entry-facts">
                <div><dt>Start date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>The bank's balance</dt><dd>{{ BankPages::balanceWords($account, $start->bank_minor) }}</dd></div>
            </dl>
            @unless ($stays)
                <ul class="defs">
                    <li>{{ $name }} is then not started: no file can be read for it until another start is given.</li>
                    <li>Lines already brought in stay and are not counted while there is no start. A new start counts those dated after it.</li>
                    <li>Nothing posted changes. Entries the start counted as settled can be reversed or voided again.</li>
                    <li><strong>The start stays in the history, marked taken off. It can't be put back; another can be given.</strong></li>
                </ul>
                <div class="form-grid after-text">
                    <div class="field span-all"><label for="q-reason">Reason</label><input id="q-reason" name="reason" maxlength="{{ BankStartsController::REASON_LIMIT }}" autocomplete="off" value="{{ $reason }}" {!! $problems->attributesWithHelp('q-reason') !!}><p class="help" id="q-reason-help">Optional: the wrong date, for example.</p>@include('books.partials.field-error', ['id' => 'q-reason'])</div>
                </div>
            @endunless
            <div class="cluster form-actions">
                @unless ($stays)<button type="submit" class="button primary" name="step" value="confirm">Take the start off</button>@endunless
                <a class="button secondary" href="{{ route('bank.starts.show', $start) }}">{{ $stays ? 'Back to the bank start' : 'Cancel' }}</a>
            </div>
        </form>
    </div>
@endsection
