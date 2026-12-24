@extends('anvil-ui::layouts.app')

{{--
    Reconcile an account: which statement (ReconcileController@show; mockups/books-0.9: reconcile-form,
    reconcile-form-card, reconcile-form-refused). It is sent as an address, so the working page can be kept.
      form        App\Http\Banking\ReconcileForm: the end date and the closing balance as typed
      account     App\Models\LedgerAccount; start: its App\Models\BankStart
      offered     App\Banking\StatementReading::offered(): the newest balance of a file's, or null
      statements  App\Banking\StatementReading::all(); latest: the one that can be undone, or null
      problems    App\Http\Books\Problems
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $name = BankPages::account($account);
    $card = BankPages::isCard($account);
    $startedOn = Dates::plain($start->start_date);
    $through = $latest === null ? null : Dates::plain($latest->end_date);
@endphp

@section('title', "Reconcile {$name}")
@section('eyebrow', "Bank, {$name}")
@section('heading', "Reconcile {$name}")

@section('content')
    <p class="page-lead">Agree the {{ $card ? 'card' : 'bank' }}'s statement with the books. It posts nothing.</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'This statement wasn\'t opened.'])
        <form method="get" action="{{ route('bank.reconcile', $account) }}" class="panel" novalidate aria-label="The statement">
            <div class="form-grid">
                <div class="field"><label for="q-end">The statement ends on</label><input type="date" id="q-end" name="end" value="{{ $form->end }}" {!! $problems->attributesWithHelp('q-end') !!}><p class="help" id="q-end-help">After <time datetime="{{ $through ?? $startedOn }}">{{ Figures::words($through ?? $startedOn) }}</time>, where {{ $through === null ? 'the bank start is' : 'the last finished statement ends' }}.</p>@include('books.partials.field-error', ['id' => 'q-end'])</div>
                <div class="field"><label for="q-close">The statement's closing balance</label>@if ($card)<div class="owed-in">@endif<input class="amount-in" id="q-close" name="closing" inputmode="decimal" autocomplete="off" value="{{ $form->closing }}" {!! $problems->attributesWithHelp('q-close') !!}>@if ($card)<span>owed</span></div>@endif<p class="help" id="q-close-help">{{ $card ? 'As the statement prints it, without a minus.' : 'Copied from the statement. A minus if the account was overdrawn.' }}</p>@include('books.partials.field-error', ['id' => 'q-close'])</div>
            </div>
            @if ($card)<label class="choice facts-note"><input type="checkbox" name="owes_me" value="1" @checked($form->owesMe)><span>The card company owes me<span class="help">Tick it when the statement prints a credit balance.</span></span></label>@endif
            @if ($offered !== null)<p class="from-file facts-note"><span>The file's own balance, to compare:</span><strong>{{ BankPages::balance($account, $offered['minor']) }} on <time datetime="{{ $offered['date'] }}">{{ Figures::words($offered['date']) }}</time></strong><span>{{ $offered['file'] === null ? '' : "From {$offered['file']}. " }}It is not filled in for you.</span></p>@endif
            <div class="cluster form-actions"><button type="submit" class="button primary">Continue</button><a class="button secondary" href="{{ route('bank.account', $account) }}">Cancel</a></div>
        </form>
        <section class="panel" aria-labelledby="q-list">
            <div class="panel-heading"><div><p class="eyebrow">Statements</p><h2 id="q-list">Finished before</h2></div></div>
            @if ($statements === [])
                <p>None yet. The first statement starts from <time datetime="{{ $startedOn }}">{{ Figures::words($startedOn) }}</time>, {{ BankPages::balance($account, $start->bank_minor) }}.</p>
            @else
                @include('bank.statements.list', ['here' => null])
            @endif
        </section>
    </div>
@endsection
