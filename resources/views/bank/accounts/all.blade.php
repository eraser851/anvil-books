@extends('anvil-ui::layouts.app')

{{--
    Every line of an account in some days, with the bank's balance after it (AccountLinesController@all;
    mockups/books-0.9, bank-all).
      list      App\Banking\AccountLines::between(), or null when the days can't be read
      inTheBooks  what each row's match has in the books, by its place (BankPages::inTheBooksOfEach())
      state     what the list is limited to, or null
      from, to  as asked for
      problems  App\Http\Books\Problems
      account, start, toMatchCount, balance, latest
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = BankPages::account($account);
    $query = array_filter(['from' => $from, 'to' => $to, 'show' => $state], static fn (?string $value): bool => $value !== null && $value !== '');
@endphp

@section('title', "{$name}, all lines")
@section('eyebrow', 'Bank')
@section('heading', $name)
@section('actions')
    @include('bank.accounts.actions')
@endsection

@section('content')
    <div class="stack-lg bank">
        @include('bank.accounts.head', ['current' => 'bank.account.lines'])
        @include('books.partials.problems', ['title' => 'The lines can\'t be shown for those dates.'])
        <form class="report-controls panel-inset" method="get" action="{{ route('bank.account.lines', $account) }}" aria-label="Which lines">
            <div class="field"><label for="a-from">From</label><input type="date" id="a-from" name="from" value="{{ $from }}" {!! $problems->attributes('a-from') !!}>@include('books.partials.field-error', ['id' => 'a-from'])</div>
            <div class="field"><label for="a-to">To</label><input type="date" id="a-to" name="to" value="{{ $to }}" {!! $problems->attributes('a-to') !!}>@include('books.partials.field-error', ['id' => 'a-to'])</div>
            <div class="field"><label for="a-show">Show</label><select id="a-show" name="show"><option value="">All lines</option><option value="matched" @selected($state === 'matched')>Matched</option><option value="to-match" @selected($state === 'to-match')>To match</option></select></div>
            <button type="submit" class="button secondary">Show</button>
            @if ($list !== null)<a class="button secondary push" href="{{ route('bank.account.lines', [$account, ...$query, 'format' => 'csv']) }}">Download CSV</a>@endif
        </form>
        @if ($list !== null)
            <section class="panel" aria-labelledby="al-h">
                <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $from }}">{{ Figures::words($from) }}</time> to <time datetime="{{ $to }}">{{ Figures::words($to) }}</time></p><h2 id="al-h">{{ $state === null ? 'Every line, as the bank wrote it' : ($state === 'matched' ? 'The matched lines' : 'The lines to match') }}</h2></div></div>
                @if ($list['rows'] === [])
                    <p>No such line is dated in these days.</p>
                @else
                    <table class="amount-table rtable money-lines">
                        <caption class="visually-hidden">Bank lines of {{ $name }}, {{ Figures::words($from) }} to {{ Figures::words($to) }}, with the running balance</caption>
                        <thead><tr><th scope="col">The bank's words</th><th scope="col">Date</th><th scope="col">State</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Balance</th></tr></thead>
                        <tbody>
                            @foreach ($list['rows'] as $index => $row)
                                <tr>
                                    <td class="lead">{{ BankPages::words($row['line']) }}@if (($check = BankPages::checkBeside($row['line']->check_number, BankPages::words($row['line']))) !== null)<span class="m-sub">{{ $check }}</span>@endif</td>
                                    <td class="full" data-label="Date"><time datetime="{{ Dates::plain($row['line']->line_date) }}">{{ Figures::short(Dates::plain($row['line']->line_date)) }}</time></td>
                                    <td class="full" data-label="State">@if ($row['match'] === null)<span class="chip warn">To match</span>@else<span class="chip ok">Matched</span> @include('bank.accounts.books', ['items' => $inTheBooks[$index]])@endif</td>
                                    <td class="num main-amount" data-label="Amount">{{ Settling::plain($row['line']->amount_minor) }}</td>
                                    <td class="num" data-label="Balance">{{ BankPages::balance($account, $row['balance']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
                <p class="sign-rule">The balance starts from {{ BankPages::balance($account, $start->bank_minor) }}, the {{ BankPages::isCard($account) ? 'card' : 'bank' }}'s own on {{ Figures::words(Dates::plain($start->start_date)) }}{{ $state === null ? '' : ', and counts every line, shown or not' }}. A run of 12 to 19 digits in the bank's words is shown with its last four only; the line itself keeps the bank's text.@if ($list['left_behind'] > 0) {{ Figures::count($list['left_behind'], 'line', 'lines') }} from under an earlier bank start {{ $list['left_behind'] === 1 ? 'is' : 'are' }} kept and not counted here.@endif</p>
            </section>
        @endif
    </div>
@endsection
