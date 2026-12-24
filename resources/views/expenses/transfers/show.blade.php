@extends('anvil-ui::layouts.app')

{{--
    A transfer's own page (TransfersController@show; drawn as an expense's, mockups/books-0.8,
    BM146: no sheet shows one).
      document     App\Models\Transfer, with its two accounts
      entry        the entry it posted
      void         date, reason, entry, row; or null
      receipts     App\Http\Expenses\DocumentPages: the receipts panel
      problems     App\Http\Books\Problems: a receipt that wasn't added
      recordedBy   the name of who recorded it, or null
      voidRefusals why it can't be voided now (empty when it can)
      card         the card it paid, or null
      news         what was just recorded (invoicing.partials.news), or null
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = $document->label();
    $key = $document->id;
    $date = Dates::plain((string) $document->transfer_date);
    $recordedOn = Clock::local($document->recorded_at)->format('Y-m-d');
    $sentence = static fn (string $text): string => preg_match('/[.!?]$/', rtrim($text)) === 1 ? rtrim($text) : rtrim($text).'.';
@endphp

@section('title', $name)
@section('eyebrow', 'Transfer')
@section('heading', $name)
@section('actions')
    <div class="chips">
        @if ($void !== null)
            <span class="chip off">Void</span>
            <span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a></span>
        @else
            <span class="chip ok">Recorded</span>
            @include('bank.partials.chip')
        @endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The receipt wasn\'t added.'])
        @include('invoicing.partials.news')
        @include('expenses.partials.receipt-news')
        @if ($void !== null)
            <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $void['date'] }}">{{ Figures::words($void['date']) }}</time> by <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a>:</strong> {{ $sentence($void['reason']) }} {{ $name }} keeps its number; it moves nothing.</div>
        @endif

        <section class="panel" aria-labelledby="facts-{{ $key }}">
            <h2 id="facts-{{ $key }}" class="visually-hidden">About {{ $name }}</h2>
            <dl class="entry-facts">
                <div><dt>Date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>From</dt><dd>{{ ExpenseWords::account($document->fromAccount) }}</dd></div>
                <div><dt>To</dt><dd>@if ($card !== null)<a href="{{ route('accounts.card', $card) }}">{{ ExpenseWords::account($document->toAccount) }}</a>@else{{ ExpenseWords::account($document->toAccount) }}@endif</dd></div>
                <div><dt>Amount</dt><dd>{{ Settling::words($document->amount_minor) }}</dd></div>
                @if ($document->reference !== null)<div><dt>Reference</dt><dd>{{ $document->reference }}</dd></div>@endif
                @if ($document->memo !== null)<div><dt>Memo</dt><dd>{{ $document->memo }}</dd></div>@endif
                <div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a></dd></div>
                @include('bank.partials.at-the-bank')
                <div><dt>Recorded</dt><dd><time datetime="{{ $recordedOn }}">{{ Figures::words($recordedOn) }}</time>@if ($recordedBy !== null) by {{ $recordedBy }}@endif</dd></div>
            </dl>
            <p>Money moved between your own accounts: it is not an expense, and it is not counted as money out.</p>
            <p class="final-line">{{ Icon::svg('lock') }}<span>Recorded documents are final: nothing changes them. A mistake is corrected by a void.</span></p>
        </section>

        @include('expenses.partials.receipts')

        @can('record-expenses')
            @if ($void === null)
                <section class="panel" aria-labelledby="act-{{ $key }}">
                    <div class="panel-heading"><div><p class="eyebrow">What can happen next</p><h2 id="act-{{ $key }}">Correcting</h2></div></div>
                    <div class="doc-actions">
                        @include('expenses.partials.void-action', ['words' => 'For a mistake: a wrong account, amount or date. A void turns its entry around, dated in open books; the transfer keeps its number.', 'void' => route('expenses.transfers.void', $document), 'copy' => null])
                    </div>
                </section>
            @endif
        @endcan
    </div>
@endsection
