@extends('anvil-ui::layouts.app')

{{--
    A refund of a vendor's credit, its own page (App\Http\Bills\BillPages; mockups/books-0.11, BM302
    credit-refund).
      document, on, entry, draws, void, bank, actions  as App\Bills\CreditRefundReading gives them
      atTheBank  what the bank has of it (App\Http\Banking\AtTheBank::of())
      recordedBy, voidedBy  names, or null
      news       what was just recorded (invoicing.partials.news), or null
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Bills\BillLinks')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = $document->label();
    $key = $document->id;
    $date = Dates::plain((string) $document->refund_date);
@endphp

@section('title', $name)
@section('eyebrow', "Refund from {$document->contact->name}")
@section('heading', $name)
@section('actions')
    <div class="chips">
        @if ($void !== null)<span class="chip off">Void</span><span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a></span>@endif
        @include('bank.partials.chip')
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('invoicing.partials.news')
        @include('expenses.bills.partials.void-news', ['noun' => 'refund'])

        <section class="panel" aria-labelledby="facts-{{ $key }}">
            <h2 id="facts-{{ $key }}" class="visually-hidden">About {{ $name }}</h2>
            <dl class="entry-facts">
                <div><dt>Vendor</dt><dd><a href="{{ route('expenses.vendors.show', $document->contact) }}">{{ $document->contact->name }}</a></dd></div>
                <div><dt>Date received</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>Amount</dt><dd>{{ Settling::words($document->amount_minor) }}</dd></div>
                <div><dt>Method</dt><dd>{{ ExpenseWords::method($document->method, $document->reference) }}</dd></div>
                <div><dt>Received into</dt><dd>{{ ExpenseWords::account($document->account) }}</dd></div>
                @if ($document->memo !== null)<div><dt>Memo</dt><dd>{{ $document->memo }}</dd></div>@endif
                @include('expenses.bills.partials.about-end')
            </dl>
            <table class="amount-table rtable">
                <caption class="visually-hidden">The credit it paid back</caption>
                <thead><tr><th scope="col">Drawn from</th><th scope="col" class="num">Amount</th></tr></thead>
                <tbody>
                    @foreach ($draws as $draw)
                        <tr @if ($void !== null) class="is-void" @endif><td class="lead"><a class="entry-no" href="{{ BillLinks::to($draw['document']) }}">{{ $draw['label'] }}</a>@if ($draw['document']->memo !== null), {{ $draw['document']->memo }}@endif</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($draw['amount']->minor()) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="final-line">{{ Icon::svg('lock') }}<span>Recorded documents are final: nothing changes them. A mistake is corrected by a void.</span></p>
        </section>

        @can('record-expenses')
            @if ($void === null)
                <section class="panel" aria-labelledby="act-{{ $key }}">
                    <div class="panel-heading"><div><h2 id="act-{{ $key }}">Correcting</h2></div></div>
                    <div class="doc-actions">
                        @include('expenses.partials.void-action', [
                            'words' => 'For a refund recorded by mistake. The void turns its entry around, and the credit it paid back is yours again.',
                            'void' => route('expenses.bills.refunds.void', $document),
                            'copy' => null,
                            'voidRefusals' => $actions['void']['refusals'],
                        ])
                    </div>
                </section>
            @endif
        @endcan
    </div>
@endsection
