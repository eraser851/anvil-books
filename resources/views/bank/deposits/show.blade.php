@extends('anvil-ui::layouts.app')

{{--
    A deposit, or a return: a payment the bank took back that had been paid in with one (DepositsController@show;
    mockups/books-0.9, deposit).
      deposit    App\Models\Deposit; payments, lines, void, returned: App\Banking\DepositReading::read()
      account    the account it went into, or came out of
      entry      its entry; reversal: its void's, or null
      payment    the payment a return took back, or null
      names      people's names by id
      atTheBank  App\Http\Banking\AtTheBank::of()
      refusals   why it can't be voided now (empty when it can)
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Models\Deposit')

@php
    $name = $deposit->label();
    $isReturn = $deposit->kind === Deposit::KIND_RETURN;
    $date = Dates::plain((string) $deposit->deposit_date);
    $voidDate = $void === null ? null : Dates::plain((string) $void->void_date);
    $on = Clock::local($deposit->recorded_at)->format('Y-m-d');
    $sentence = static fn (string $text): string => preg_match('/[.!?]$/', rtrim($text)) === 1 ? rtrim($text) : rtrim($text).'.';
@endphp

@section('title', $name)
@section('eyebrow', $isReturn ? 'Taken back by the bank' : 'Deposit')
@section('heading', $name)
@section('actions')
    <div class="chips">
        @if ($void !== null)
            <span class="chip off">Void</span><span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $reversal) }}">{{ $reversal->number }}</a></span>
        @else
            <span class="chip ok">Recorded</span>
            @include('bank.partials.chip')
        @endif
    </div>
@endsection

@section('content')
    <div class="stack-lg bank">
        @include('invoicing.partials.news', ['news' => session('news')])
        @include('bank.partials.news')
        @if ($void !== null)
            <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $voidDate }}">{{ Figures::words($voidDate) }}</time> by <a class="entry-no" href="{{ route('journal.entry', $reversal) }}">{{ $reversal->number }}</a>:</strong> {{ $sentence($void->reason) }}</div>
        @endif
        <section class="panel" aria-labelledby="df-h">
            <h2 id="df-h" class="visually-hidden">About {{ $name }}</h2>
            <dl class="entry-facts">
                <div><dt>Date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>{{ $isReturn ? 'Out of' : 'Into' }}</dt><dd>{{ BankPages::account($account) }}</dd></div>
                <div><dt>Amount</dt><dd>{{ Settling::words($deposit->amount_minor) }}</dd></div>
                @if ($payment !== null)<div><dt>Payment returned</dt><dd><a class="entry-no" href="{{ route('sales.payment', $payment) }}">Payment {{ $payment->id }}</a></dd></div>@endif
                <div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a></dd></div>
                @include('bank.partials.at-the-bank')
                <div><dt>Recorded</dt><dd><time datetime="{{ $on }}">{{ Figures::words($on) }}</time>@if (isset($names[$deposit->recorded_by])) by {{ $names[$deposit->recorded_by] }}@endif</dd></div>
                @if ($deposit->memo !== null)<div><dt>Memo</dt><dd>{{ $deposit->memo }}</dd></div>@endif
            </dl>
            @if ($payments !== [])
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The payments {{ $name }} holds</caption>
                    <thead><tr><th scope="col">Payment</th><th scope="col">Customer</th><th scope="col">Method</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($payments as $row)
                            @php
                                $held = $row['line']->payment;
                                $back = $returned[$held->id] ?? null;
                            @endphp
                            <tr>
                                <td class="lead"><a class="entry-no" href="{{ route('sales.payment', $held) }}">Payment {{ $held->id }}</a>@if ($back !== null) <span class="chip warn">Returned by the bank with <a class="entry-no" href="{{ route('bank.deposits.show', $back) }}">{{ $back->label() }}</a></span>@endif</td>
                                <td class="full" data-label="Customer">{{ $row['customer'] }}</td>
                                <td data-label="Method">{{ ucfirst(Settling::method((string) $held->method, $held->reference)) }}</td>
                                <td class="num" data-label="Amount">{{ Settling::plain($row['line']->amount_minor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @if ($lines === [])<tfoot><tr class="total-row"><td class="full" colspan="3">Paid in</td><td class="num" data-label="Amount">{{ Settling::plain($deposit->amount_minor) }}</td></tr></tfoot>@endif
                </table>
            @endif
            @if ($lines !== [])
                <table class="amount-table rtable">
                    <caption class="visually-hidden">What else {{ $name }} holds</caption>
                    <thead><tr><th scope="col">{{ $payments === [] ? 'It holds' : 'Also in it' }}</th><th scope="col">Memo</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr>
                                <td class="lead">{{ BankPages::account($line->account) }}</td>
                                <td class="full" data-label="Memo">{{ $line->memo }}</td>
                                <td class="num" data-label="Amount">{{ Settling::plain($line->amount_minor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full" colspan="2">Paid in{{ $payments === [] ? '' : ', the payments and these' }}</td><td class="num" data-label="Amount">{{ Settling::plain($deposit->amount_minor) }}</td></tr></tfoot>
                </table>
            @endif
            <p class="final-line">{{ Icon::svg('lock') }}<span>Recorded documents are final: nothing changes them.@if (! $isReturn) A mistake is corrected by a void.@endif</span></p>
        </section>
        @if ($void === null)
            @can('reconcile-bank')
                <section class="panel" aria-labelledby="da-h">
                    <div class="panel-heading"><div><p class="eyebrow">What can happen next</p><h2 id="da-h">Correcting</h2></div></div>
                    @if ($refusals === [])
                        <p>A deposit recorded by mistake is voided and recorded again. Its payments then wait in undeposited funds as before.</p>
                        <div class="cluster form-actions"><a class="button secondary" href="{{ route('bank.deposits.void', $deposit) }}">Void {{ $name }}</a></div>
                    @elseif ($isReturn)
                        <p>A return is not voided: the bank did take the payment back. If it was paid again, record a new payment.</p>
                    @else
                        <p><strong>Void is not available:</strong> @include('bank.partials.refusals', ['entryId' => $deposit->entry_id])</p>
                        @if ($payments !== [])<p>If the bank takes one of these payments back, record that from the bank's line: it needs no void of the deposit.</p>@endif
                    @endif
                </section>
            @endcan
        @endif
    </div>
@endsection
