@extends('anvil-ui::layouts.app')

{{--
    What a run recorded, and what it did not (BillPaymentRunsController@show; mockups/books-0.11:
    BM287 record-payments-done, BM288 record-payments-part).
      rows      by vendor: vendor, bills (ids), amount, reference, refused (sentences), payment or null
      payments  App\Models\BillPayment, each the run recorded
      account, on, holds  the account they are paid from, their date, and what it holds then; or null
--}}

@use('App\Http\Bills\SettlementQuestion')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')

@php
    [$made, $asked] = [count($payments), count($rows)];
    $all = $made === $asked;
    $sum = array_sum(array_map(static fn ($payment): int => $payment->amount_minor, $payments));
    $heading = match (true) {
        $all => $made === 1 ? 'Payment recorded' : 'Payments recorded',
        $made === 0 => 'No payment recorded',
        default => "{$made} of {$asked} payments recorded",
    };
    $were = $made === 1 ? '1 payment was recorded' : "{$made} payments were recorded";
    $card = $account !== null && SettlementQuestion::isCard($account);
@endphp

@section('title', $heading)
@section('eyebrow', 'Record bill payments')
@section('heading', $heading)
@section('actions')
    <a class="button primary" href="{{ route('expenses.bills') }}">Back to bills</a>
@endsection

@section('content')
    <div class="stack-lg">
        @foreach ($rows as $row)
            @if ($row['payment'] === null)
                <div class="notice danger" role="alert"><strong>The payment to {{ $row['vendor'] }} wasn't recorded.</strong> {{ implode(' ', $row['refused']) }} Nothing was recorded for that vendor.@if ($row['reference'] !== '') If you have written check {{ $row['reference'] }}, keep it back or record it another way.@endif</div>
            @endif
        @endforeach
        @if ($made > 0)
            <div class="notice success" role="status">@if ($all)<strong>{{ $were }}, {{ Settling::words($sum) }} in all.</strong>@else<strong>{{ $were }}.</strong> {{ $made === 1 ? 'It stands' : 'They stand' }}: the refusal of one payment does not undo another.@endif</div>
        @endif
        <section class="panel" aria-labelledby="rd">
            <div class="panel-heading"><div><h2 id="rd">{{ $all ? 'What was recorded' : 'What was asked for' }}</h2></div></div>
            <table class="amount-table rtable apply-table">
                <caption class="visually-hidden">{{ $all ? 'The payments, one for each vendor, by name' : 'Each payment and whether it was recorded' }}</caption>
                <thead><tr><th scope="col">Vendor</th><th scope="col">Bills</th><th scope="col" class="num">Amount</th><th scope="col">{{ $all ? 'Recorded as' : 'Result' }}</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php
                            $payment = $row['payment'];
                            // What the payment's own form put on bills, whatever became of it since.
                            $bills = $payment === null ? $row['bills'] : $payment->applications->where('request_key', $payment->request_key)->pluck('vendor_bill_id')->all();
                            $how = $payment === null ? '' : ExpenseWords::method($payment->method, $payment->reference);
                        @endphp
                        <tr><td class="lead">{{ $row['vendor'] }}</td><td data-label="Bills">@foreach ($bills as $bill)<a class="entry-no" href="{{ route('expenses.bills.show', $bill) }}">Bill {{ $bill }}</a>@if (! $loop->last), @endif @endforeach</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($payment === null ? $row['amount'] : $payment->amount_minor) }}</td><td class="full" data-label="{{ $all ? 'Recorded as' : 'Result' }}">@if ($payment === null)<span class="chip warn">Not recorded</span>@else @if (! $all)<span class="chip ok">Recorded</span> @endif<a class="entry-no" href="{{ route('expenses.bills.payments.show', $payment) }}">{{ $payment->label() }}</a>, {{ lcfirst($how) }}, <a class="entry-no" href="{{ route('journal.entry', $payment->entry) }}">{{ $payment->entry->number }}</a>@endif</td></tr>
                    @endforeach
                </tbody>
                @if ($all)
                    <tfoot><tr class="total-row"><td class="full">{{ Figures::count($made, 'payment', 'payments') }}</td><td class="hide-phone"></td><td class="num main-amount" data-label="Amount">{{ Settling::plain($sum) }}</td><td class="hide-phone"></td></tr></tfoot>
                @endif
            </table>
            @if ($account !== null)
                <dl class="figure-rows doc-totals"><div class="total-fig"><dt>{{ ExpenseWords::account($account) }}{{ $card ? ', owed' : '' }} on <time datetime="{{ $on }}">{{ Figures::words($on) }}</time></dt><dd>{{ Settling::plain($card ? -$holds : $holds) }}</dd></div></dl>
            @endif
        </section>
    </div>
@endsection
