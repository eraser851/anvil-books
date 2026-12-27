@extends('anvil-ui::layouts.app')

{{--
    Settings › Bills (BillsSettingsController; mockups/books-0.11, BM306, settings-bills).
      typed      the start date as typed, or the one offered
      problems   App\Http\Books\Problems
      startDate  the start date for bills, or null
      fixed      whether a bill, a credit or a payment exists, so the start date is fixed
      suggested  the date offered while none is set (the books' start date), or null
      payables   the payables account, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')

@php
    $account = $payables === null ? 'accounts payable' : ExpenseWords::account($payables);
    $means = "From this day payables move only through bills, vendor credits and payments: a journal entry, an expense or a vendor refund can't post to {$account}.";
@endphp

@section('title', 'Bills')
@section('eyebrow', 'Settings')
@section('heading', 'Bills')

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @include('books.partials.problems', ['title' => 'The start date wasn\'t saved.'])
        @if ($startDate === null && ! $problems->any())
            <div class="notice info" role="status"><strong>Set the start date to begin.</strong> Nothing can be recorded or carried in until it is set. Choose the first day you will record bills here.</div>
        @endif

        @if ($fixed && $startDate !== null)
            <section class="panel" aria-labelledby="s-start-title">
                <h2 class="field-label settings-part" id="s-start-title">Start date for bills</h2>
                <p class="readonly-value"><time datetime="{{ $startDate }}">{{ Figures::words($startDate) }}</time></p>
                <p class="help">Fixed: a bill, a credit or a payment is entered, so the start date can't change. {{ $means }}</p>
            </section>
        @else
            <form method="post" action="{{ route('bills-settings.update') }}" class="panel" novalidate aria-label="Bills settings">
                @csrf
                <h2 class="field-label settings-part">Start date for bills</h2>
                <div class="form-grid">
                    <div class="field"><label for="s-start">Start date for bills</label><input type="date" id="s-start" name="start_date" value="{{ $typed }}" {!! $problems->attributesWithHelp('s-start') !!}><p class="help" id="s-start-help">@if ($suggested !== null && $startDate === null)Offered as the day your books start. @endif Set once: it can change until the first bill, credit or payment is entered, and is fixed from then on. {{ $means }}</p>@include('books.partials.field-error', ['id' => 's-start'])</div>
                </div>
                <div class="cluster form-actions"><button type="submit" class="button primary">Save</button></div>
            </form>
        @endif

        <section class="panel" aria-labelledby="s-movein">
            <div class="panel-heading"><div><h2 id="s-movein">Open bills from before</h2></div></div>
            @if ($startDate !== null)
                <p>Bills and credits from before <time datetime="{{ $startDate }}">{{ Figures::words($startDate) }}</time> are entered as carried-in bills, so they can be paid and aged. They post nothing.</p>
                <div class="cluster"><a class="button secondary" href="{{ route('bills-settings.carry-in') }}">Carried-in bills</a></div>
            @else
                <p>Bills and credits from before the start date are entered as carried-in bills, so they can be paid and aged. They post nothing. Set the start date first.</p>
            @endif
        </section>
    </div>
@endsection
