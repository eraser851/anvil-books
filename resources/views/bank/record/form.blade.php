@extends('anvil-ui::layouts.app')

{{--
    "Record as": what a bank line is, recorded and matched to it in one step (RecordingsController; mockups/books-0.9:
    record-expense, record-vendor-refund, record-transfer, record-tax, record-payment, record-customer-refund,
    record-deposit, record-changed, record-closed; mockups/books-0.11: record-bill-payment).
      record    App\Http\Banking\RecordForm: the date, the amount, what every form carries
      line, account, kind
      problems, closedThrough
      startDate  of the two of vendor bills alone: the start date for bills, or null, which the page then says first
    and what the kind's own part of the form needs (RecordForm::data()).
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\RecordWords')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $title = 'Record '.RecordWords::a($kind);
    $closed = $record->inClosedBooks($closedThrough);
    $dateHelp = $closed ? 'The first day after the books\' closed date.' : 'Starts as the bank\'s date. It may be earlier, never later.';
    $bankDate = Dates::plain($line->line_date);
@endphp

@section('title', $title)
@section('eyebrow', 'Bank, '.BankPages::account($account))
@section('heading', $title)

@section('content')
    <p class="page-lead">{{ RecordWords::lead($kind) }}</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'This '.RecordWords::noun($kind).' wasn\'t recorded.'])
        @includeWhen(in_array($kind->value, ['bill_payment', 'vendor_credit_refund'], true), 'expenses.bills.start-note')
        @if ($closed)
            <div class="notice warning" role="status"><strong>The bank's line is dated <time datetime="{{ $bankDate }}">{{ Figures::words($bankDate) }}</time>, in closed books.</strong> The date below is the first open day instead. The match still holds: the reconcile page names the two dates.</div>
        @endif
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => $closed ? null : 'The bank\'s line is dated after that.'])
        @includeWhen($kind->value === 'customer_payment', 'bank.record.several')

        <form method="post" action="{{ route('bank.record.store', [$line, $kind->value]) }}" class="panel" novalidate aria-label="{{ $title }}">
            @csrf
            {{-- Enter in a field draws the form again with its sums: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="attempt" value="{{ $record->attempt }}">
            @if ($record->rule !== null)<input type="hidden" name="rule" value="{{ $record->rule }}">@endif
            <div class="line-fixed">@include('bank.partials.side', ['label' => 'The bank\'s line', 'lines' => BankPages::side([$line])])<p class="m-why">The amount and the account are the bank's line's and cannot be changed here. What you record is matched to the line in the same step.</p></div>
            @include('bank.record.'.str_replace('_', '-', $kind->value))
            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record and match</button>
                <a class="button secondary" href="{{ route('bank.account', $account) }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.</p>
        </form>
    </div>
@endsection
