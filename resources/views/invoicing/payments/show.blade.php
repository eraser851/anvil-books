@extends('anvil-ui::layouts.app')

{{--
    A payment (PaymentsController@show; mockups/books-0.7: payment, payment-repeat,
    payment-voided): what it paid, credit applied later and released, refunds drawn from it,
    its receipt, and its void.
      payment       App\Models\CustomerPayment
      contact       App\Models\Contact, or null
      account       the account it was received into, or null
      entry         its entry (id, number), or null; reversal: its void's entry, or null
      void          App\Models\DocumentVoid, or null
      rows          date, name, url, what, amount_minor: what it paid, oldest first
      on            the date of the figures
      applied       what it has paid on invoices, on the date; refunded: refunded from it
      left          what is left of it as credit, on the date
      voidRefusals  why it can't be voided on the date (empty when it can)
      atTheBank     what the bank has of it (App\Http\Banking\AtTheBank::of()); waits: whether it is still to be paid in; paidInWith, returned: its deposit, and the bank's line that took it back, or null
      news          what was just recorded (invoicing.partials.news), or null
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')

@php
    $name = 'Payment '.$payment->id;
    $date = Dates::plain((string) $payment->payment_date);
    $customer = $contact?->name ?? '';
    $sentence = static fn (string $text): string => preg_match('/[.!?]$/', rtrim($text)) === 1 ? rtrim($text) : rtrim($text).'.';
@endphp

@section('title', $name)
@section('eyebrow', 'Payment from '.$customer)
@section('heading', $name)
@section('actions')
    <div class="chips">
        @if ($void !== null)
            <span class="chip off">Void</span>
            @if ($reversal !== null)<span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $reversal->id) }}">{{ $reversal->number }}</a></span>@endif
        @else
            <span class="chip ok">Recorded</span>
            @include('bank.partials.chip')
        @endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('invoicing.partials.news')
        @include('bank.partials.news')
        @if ($void !== null)
            @php($voidDate = Dates::plain((string) $void->void_date))
            <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $voidDate }}">{{ Figures::words($voidDate) }}</time>@if ($reversal !== null) by <a class="entry-no" href="{{ route('journal.entry', $reversal->id) }}">{{ $reversal->number }}</a>@endif:</strong> {{ $sentence($void->reason) }}</div>
        @endif

        <section class="panel" aria-labelledby="facts-p{{ $payment->id }}">
            <h2 id="facts-p{{ $payment->id }}" class="visually-hidden">About payment {{ $payment->id }}</h2>
            <dl class="entry-facts">
                <div><dt>Customer</dt><dd>@if ($contact !== null)<a href="{{ route('sales.customer', $contact) }}">{{ $customer }}</a>@endif</dd></div>
                <div><dt>Date received</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>Amount</dt><dd>{{ Settling::words($payment->amount_minor) }}</dd></div>
                <div><dt>Method</dt><dd>{{ Settling::method($payment->method, $payment->reference) }}</dd></div>
                @if ($account !== null)<div><dt>Into</dt><dd>{{ $account->code }} {{ $account->name }}</dd></div>@endif
                @if ($entry !== null)<div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry->id) }}">{{ $entry->number }}</a></dd></div>@endif
                @include('bank.partials.at-the-bank')
                @if ($waits)<div><dt>Paid in</dt><dd>Not yet. It waits in <a href="{{ route('bank.undeposited') }}">undeposited funds</a></dd></div>@endif
                @if ($paidInWith !== null)<div><dt>Paid in with</dt><dd><a class="entry-no" href="{{ $paidInWith['url'] }}">{{ $paidInWith['name'] }}</a>@foreach ($paidInWith['bank'] as $fact), {{ lcfirst($fact['term']) }}: @include('bank.partials.at-the-bank-words')@endforeach</dd></div>@endif
                @if ($returned !== null)<div><dt>Returned by the bank</dt><dd><a href="{{ $returned['url'] }}"><time datetime="{{ $returned['date'] }}">{{ Figures::words($returned['date']) }}</time></a>@if ($returned['name'] !== null), with <a class="entry-no" href="{{ $returned['deposit'] }}">{{ $returned['name'] }}</a>@endif @if ($returned['entry'] !== null)(<a class="entry-no" href="{{ route('journal.entry', $returned['entry']) }}">{{ $returned['entry']->number }}</a>)@endif</dd></div>@endif
                @if ($payment->memo !== null && $payment->memo !== '')<div><dt>Memo</dt><dd>{{ $payment->memo }}</dd></div>@endif
            </dl>
            @if ($rows === [])
                <p>It paid no invoice: the whole amount was kept as credit.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">What payment {{ $payment->id }} paid</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Invoice or refund</th><th scope="col">What</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr><td data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td><td class="lead"><a class="entry-no" href="{{ $row['url'] }}">{{ $row['name'] }}</a></td><td data-label="What">{{ $row['what'] }}</td><td class="num" data-label="Amount">{{ $row['amount_minor'] < 0 ? '('.Settling::plain(-$row['amount_minor']).')' : Settling::plain($row['amount_minor']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <dl class="figure-rows doc-totals">
                <div><dt>Amount</dt><dd>{{ Settling::plain($payment->amount_minor) }}</dd></div>
                <div><dt>Applied to invoices</dt><dd>{{ Settling::plain($applied) }}</dd></div>
                @if ($refunded !== 0)<div><dt>Refunded</dt><dd>{{ Settling::plain($refunded) }}</dd></div>@endif
                <div class="total-fig"><dt>{{ $void === null ? 'Left as credit' : 'Credit after the void' }}</dt><dd>{{ Settling::plain($left) }}</dd></div>
            </dl>
            <p class="server-note">On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>. An amount in brackets was released: it no longer counts against that invoice.</p>
        </section>

        <section class="panel" aria-labelledby="rc-{{ $payment->id }}">
            <div class="panel-heading"><div><p class="eyebrow">Receipt</p><h2 id="rc-{{ $payment->id }}">For the customer</h2></div></div>
            <div class="cluster"><a class="button secondary" href="{{ route('sales.payment.receipt', ['payment' => $payment->id, 'download' => 1]) }}">{{ Icon::svg('download') }}<span>Download receipt</span></a><a class="button secondary" href="{{ route('sales.payment.receipt', $payment) }}">{{ BooksIcons::svg('print') }}<span>Print receipt</span></a></div>
            <p class="stored-line">{{ Icon::svg('info') }}<span>A <span class="term">receipt</span> is made when you ask, from the payment as recorded, and is not stored. It says on it the day it was made.@if ($void !== null) It says the payment is void.@endif</span></p>
        </section>

        @can('manage-sales')
            @if ($void === null)
                <section class="panel" aria-labelledby="pv-{{ $payment->id }}">
                    <div class="panel-heading"><div><p class="eyebrow">Correcting it</p><h2 id="pv-{{ $payment->id }}">Void this payment</h2></div></div>
                    @if ($voidRefusals === [])
                        <div class="cluster"><a class="button secondary" href="{{ route('sales.payment.void', $payment) }}">Void payment {{ $payment->id }}</a></div>
                    @endif
                    <p>A payment recorded by mistake (the wrong customer, the wrong amount) is voided and recorded again. The void turns its entry around and releases what it paid. It is refused if it would leave the customer's credit below zero.</p>
                    @if ($voidRefusals !== [])
                        <p class="disabled-note">Void is not available: @include('bank.partials.refusals', ['refusals' => $voidRefusals, 'entryId' => $payment->entry_id])</p>
                    @endif
                </section>
            @endif
        @endcan
    </div>
@endsection
