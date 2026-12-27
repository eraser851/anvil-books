@extends('anvil-ui::layouts.app')

{{--
    A payment of bills, its own page (App\Http\Bills\BillPages; mockups/books-0.11: BM292
    bill-payment, BM293 bill-payment-void, BM294 bill-payment-copy, BM295 bill-payment-matched).
      document, on, figures, entry, settled, refunds, void, copied_from, copies, bank, actions
                 as App\Bills\BillPaymentReading gives them
      atTheBank  what the bank has of it (App\Http\Banking\AtTheBank::of())
      recordedBy, voidedBy  names, or null
      news       what was just recorded (invoicing.partials.news), or null
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = $document->label();
    $key = $document->id;
    $date = Dates::plain((string) $document->payment_date);
    $left = $figures['left_minor'];
    $voided = $void !== null && $void['date'] <= $on;
    $releases = in_array(true, array_map(static fn (array $row): bool => $row['amount']->isNegative(), $settled), true);
@endphp

@section('title', $name)
@section('eyebrow', "Payment to {$document->contact->name}")
@section('heading', $name)
@section('actions')
    <div class="chips">
        @if ($void !== null)<span class="chip off">Void</span><span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a></span>@elseif ($left > 0)<span class="chip accent">Credit left</span>@endif
        @include('bank.partials.chip')
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('bank.partials.news')
        @include('invoicing.partials.news')
        @include('expenses.bills.partials.void-news', ['noun' => 'payment'])

        <section class="panel" aria-labelledby="facts-{{ $key }}">
            <h2 id="facts-{{ $key }}" class="visually-hidden">About {{ $name }}</h2>
            <dl class="entry-facts">
                <div><dt>Vendor</dt><dd><a href="{{ route('expenses.vendors.show', $document->contact) }}">{{ $document->contact->name }}</a></dd></div>
                <div><dt>Date paid</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>Amount</dt><dd>{{ Settling::words($document->amount_minor) }}</dd></div>
                <div><dt>Method</dt><dd>{{ ExpenseWords::method($document->method, $document->reference) }}</dd></div>
                <div><dt>Paid from</dt><dd>{{ ExpenseWords::account($document->account) }}</dd></div>
                @if ($document->memo !== null)<div><dt>Memo</dt><dd>{{ $document->memo }}</dd></div>@endif
                @include('expenses.bills.partials.about-end', ['returned' => $bank['returned']])
            </dl>
            @include('expenses.bills.partials.went', ['caption' => "What {$name} paid", 'second' => $refunds === [] ? 'Bill' : 'Bill or refund', 'own' => 'Paid'])
            <dl class="figure-rows doc-totals">
                <div><dt>Amount</dt><dd>{{ Settling::plain($figures['amount_minor']) }}</dd></div>
                <div><dt>Applied to bills</dt><dd>{{ Settling::plain($figures['applied_minor']) }}</dd></div>
                @if ($figures['refunded_minor'] !== 0)<div><dt>Refunded</dt><dd>{{ Settling::plain($figures['refunded_minor']) }}</dd></div>@endif
                <div class="total-fig"><dt>{{ $voided ? 'Credit after the void' : 'Left as credit' }}</dt><dd>{{ Settling::plain($left) }}</dd></div>
            </dl>
            <p class="server-note">On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>.{{ $releases ? ' A minus was released: it no longer counts against that bill.' : '' }}</p>
            <p class="final-line">{{ Icon::svg('lock') }}<span>Recorded documents are final: nothing changes them. A mistake is corrected by a void{{ $void === null ? ', or by "Void and copy"' : '' }}.</span></p>
        </section>

        @can('record-expenses')
            @if ($void === null)
                <section class="panel" aria-labelledby="act-{{ $key }}">
                    <div class="panel-heading"><div><h2 id="act-{{ $key }}">{{ $left > 0 ? 'Using the credit, correcting' : 'Correcting' }}</h2></div></div>
                    <div class="doc-actions">
                        @include('expenses.bills.partials.credit-actions')
                        @include('expenses.bills.partials.take-off', ['words' => 'For an amount put on the wrong bill. The bill is owed it again, and it is left as credit: nothing posts, and the payment stands.'])
                        @include('expenses.partials.void-action', [
                            'words' => 'For a payment recorded by mistake: the wrong vendor, account or amount. The void turns its entry around and releases what it paid. "Void and copy" then opens the form filled from it.',
                            'void' => route('expenses.bills.payments.void', $document),
                            'copy' => route('expenses.bills.payments.void', ['payment' => $document->id, 'copy' => 1]),
                            'voidRefusals' => $actions['void']['refusals'],
                            'documents' => true,
                        ])
                    </div>
                </section>
            @endif
        @endcan
    </div>
@endsection
