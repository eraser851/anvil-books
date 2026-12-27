@extends('anvil-ui::layouts.app')

{{--
    Taking off a bill what was put on it (CreditUsesController@takeOffForm and @takeOff). No sheet of
    mockups/books-0.11 draws it: it follows the form of a void (expenses.void).
      application    App\Models\BillApplication: what was put on the bill
      bill, source   the bill, with its vendor; the payment or the credit it came from
      applied        the date it was put on
      date, reason   as typed
      key            the form's request key
      problems       App\Http\Books\Problems
      closedThrough  the lock date, or null
--}}

@use('App\Http\Bills\BillLinks')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $amount = Settling::words($application->amount_minor);
    $title = "Take {$amount} off {$bill->label()}";
@endphp

@section('title', $title)
@section('eyebrow', $bill->label())
@section('heading', $title)

@section('content')
    <p class="page-lead">For an amount put on the wrong bill. {{ $bill->label() }} is owed it again, and it is left as credit with {{ $bill->contact->name }}. Nothing posts.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'Nothing was taken off.'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'It is taken off after it.'])

        <form method="post" action="{{ route('expenses.bills.take-off.store', $application) }}" class="panel" novalidate aria-label="{{ $title }}">
            @csrf
            <input type="hidden" name="key" value="{{ $key }}">
            <dl class="entry-facts">
                <div><dt>Bill</dt><dd><a class="entry-no" href="{{ BillLinks::to($bill) }}">{{ $bill->label() }}</a></dd></div>
                <div><dt>Vendor</dt><dd>{{ $bill->contact->name }}</dd></div>
                <div><dt>From</dt><dd><a class="entry-no" href="{{ BillLinks::to($source) }}">{{ $source->label() }}</a></dd></div>
                <div><dt>Put on it</dt><dd><time datetime="{{ $applied }}">{{ Figures::words($applied) }}</time></dd></div>
                <div><dt>Amount</dt><dd>{{ $amount }}</dd></div>
            </dl>
            <div class="form-grid">
                <div class="field"><label for="t-date">Date</label><input type="date" id="t-date" name="date" value="{{ $date }}" {!! $problems->attributesWithHelp('t-date') !!}><p class="help" id="t-date-help">On or after the day it was put on, and after the books' closed date.</p>@include('books.partials.field-error', ['id' => 't-date'])</div>
                <div class="field span-all"><label for="t-reason">Reason</label><textarea id="t-reason" name="reason" rows="2" maxlength="{{ App\Bills\BillSettlements::REASON_LIMIT }}" {!! $problems->attributes('t-reason') !!}>{{ $reason }}</textarea>@include('books.partials.field-error', ['id' => 't-reason'])</div>
            </div>
            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="step" value="ask">Take it off</button>
                <a class="button secondary" href="{{ BillLinks::to($bill) }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.</p>
        </form>
    </div>
@endsection
