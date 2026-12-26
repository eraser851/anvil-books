@extends('anvil-ui::layouts.app')

{{--
    What waits to be paid in (DepositsController@undeposited; mockups/books-0.9, undeposited).
      account  the undeposited funds account, or null when no account has that role
      today    the books' day
      waiting  App\Banking\UndepositedFunds::waiting()
      balance, inToday, other   App\Banking\UndepositedFunds::on(today): the account's balance, what of it waits, and what
                                else was posted to it
--}}

@use('App\Banking\UndepositedFunds')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $sum = array_sum(array_map(static fn (array $row): int => $row['payment']->amount_minor, $waiting));
    // A payment dated after today waits already and is not in today's balance yet.
    $alone = $other === [] && $sum === $balance->minor();
@endphp

@section('title', 'Undeposited funds')
@section('eyebrow', 'Deposits')
@section('heading', 'Undeposited funds')
@section('actions')
    @can('reconcile-bank')<a class="button primary" href="{{ route('bank.deposits.create') }}">New deposit</a>@endcan
@endsection

@section('content')
    <p class="page-lead">Payments received and not yet paid in to a bank. It reads 0.00 when everything is paid in.</p>
    <div class="stack-lg bank">
        <section class="panel" aria-labelledby="u-h">
            <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $today }}">{{ Figures::words($today) }}</time></p><h2 id="u-h">{{ $waiting === [] ? 'Nothing is waiting' : 'Waiting, the oldest first' }}</h2></div></div>
            @if ($account === null)
                <p>No account in the chart is the one for undeposited funds, so payments go straight into a bank account.</p>
            @elseif ($waiting === [])
                <p>Every payment is paid in. To have a check or cash wait here, choose {{ BankPages::account($account) }} as "Received into" when you record the payment.</p>
            @else
                <table class="amount-table rtable money-lines">
                    <caption class="visually-hidden">Payments in Undeposited funds, the oldest first</caption>
                    <thead><tr><th scope="col">Payment</th><th scope="col">Received</th><th scope="col">Method</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($waiting as $row)
                            @php
                                $payment = $row['payment'];
                                $received = Dates::plain((string) $payment->payment_date);
                            @endphp
                            <tr>
                                <td class="lead"><a class="entry-no" href="{{ route('sales.payment', $payment) }}">Payment {{ $payment->id }}</a><span class="m-sub">{{ $row['customer'] }}</span></td>
                                <td class="full" data-label="Received"><time datetime="{{ $received }}">{{ Figures::short($received) }}</time>@if ($row['days'] > UndepositedFunds::WAITING_LONG_DAYS), {{ $row['days'] }} days ago @endif</td>
                                <td data-label="Method">{{ ucfirst(Settling::method((string) $payment->method, $payment->reference)) }}</td>
                                <td class="num main-amount" data-label="Amount">{{ Settling::plain($payment->amount_minor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full" colspan="3">{{ $alone ? BankPages::account($account) : 'Waiting' }}</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($sum) }}</td></tr></tfoot>
                </table>
            @endif
        </section>
        @if ($account !== null && ! $alone)
            <section class="panel" aria-labelledby="uo-h">
                <div class="panel-heading"><div><p class="eyebrow">{{ BankPages::account($account) }}</p><h2 id="uo-h">Its balance today</h2></div></div>
                <dl class="figure-rows doc-totals wide-rows">
                    <div><dt>Payments waiting, received by today</dt><dd>{{ Settling::plain($inToday->minor()) }}</dd></div>
                    @foreach ($other as $line)
                        <div><dt><a class="entry-no" href="{{ route('journal.entry', $line['entry_id']) }}">{{ $line['number'] }}</a><span class="fig-note"><time datetime="{{ $line['date'] }}">{{ Figures::short($line['date']) }}</time>{{ $line['memo'] === null ? '' : ", {$line['memo']}" }}</span></dt><dd>{{ Settling::plain($line['amount']->minor()) }}</dd></div>
                    @endforeach
                    <div class="total-fig"><dt>{{ BankPages::account($account) }}</dt><dd>{{ Settling::plain($balance->minor()) }}</dd></div>
                </dl>
                @if ($other !== [])<p class="sign-rule">An entry that is not a payment or a deposit is not paid in by a deposit. Put it right with an entry of its own.</p>@endif
            </section>
        @endif
        <p class="sign-rule">Home says so when a payment has waited more than {{ UndepositedFunds::WAITING_LONG_DAYS }} days.</p>
    </div>
@endsection
