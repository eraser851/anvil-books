@extends('anvil-ui::layouts.app')

{{--
    A bank start's own page (BankStartsController@show; no sheet draws it): what was given, by whom, its
    outstanding items, what it holds in place, and taking it off.
      start        App\Models\BankStart, with its removal
      account      App\Models\LedgerAccount
      items        App\Http\Banking\BankPages::inTheBooks() of its outstanding items
      names        people's names by id
      lastFour     the last four of the account number its files name, or null
      numberKept   whether such a number is kept
      stays        why it can't be taken off now (empty when it can)
--}}

@use('Anvil\Core\Clock')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = BankPages::account($account);
    $date = Dates::plain($start->start_date);
    $given = Clock::local($start->started_at)->format('Y-m-d');
    $off = $start->removal === null ? null : Clock::local($start->removal->removed_at)->format('Y-m-d');
    $news = session('bank_start');
@endphp

@section('title', "Bank start of {$name}")
@section('eyebrow', 'Bank start')
@section('heading', $name)
@section('actions')
    <div class="chips"><span class="chip {{ $off === null ? 'ok' : 'off' }}">{{ $off === null ? 'Started' : 'Taken off' }}</span></div>
@endsection

@section('content')
    <div class="stack-lg bank">
        @if ($news === 'given')
            <div class="notice success" role="status"><strong>{{ $name }} is started.</strong> <p>Nothing was posted. Next, import a file from the bank or type a line.</p></div>
        @elseif ($news === 'again')
            <div class="notice info" role="status"><strong>This form was sent already.</strong> <p>{{ $name }} was started once; nothing new was kept.</p></div>
        @elseif ($news === 'off' || $news === 'off-again')
            <div class="notice {{ $news === 'off' ? 'success' : 'info' }}" role="status"><strong>{{ $news === 'off' ? 'The bank start is taken off.' : 'The bank start was taken off already.' }}</strong> <p>{{ $name }} can be given another.</p></div>
        @endif

        <section class="panel" aria-labelledby="bs-facts">
            <h2 id="bs-facts" class="visually-hidden">About this bank start</h2>
            <dl class="entry-facts">
                <div><dt>Start date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>The bank's balance</dt><dd>{{ BankPages::balanceWords($account, $start->bank_minor) }}</dd></div>
                <div><dt>The books' balance</dt><dd>{{ BankPages::balanceWords($account, $start->book_minor) }}</dd></div>
                <div><dt>Given</dt><dd><time datetime="{{ $given }}">{{ Figures::words($given) }}</time>@if (isset($names[$start->started_by])) by {{ $names[$start->started_by] }}@endif</dd></div>
                @if ($off !== null)<div><dt>Taken off</dt><dd><time datetime="{{ $off }}">{{ Figures::words($off) }}</time>@if (isset($names[$start->removal->removed_by])) by {{ $names[$start->removal->removed_by] }}@endif @if ($start->removal->reason !== null): {{ $start->removal->reason }}@endif</dd></div>@endif
                @if ($numberKept)<div><dt>Its files name</dt><dd>{{ $lastFour === null ? 'An account' : "An account ending {$lastFour}" }}. @can('reconcile-bank')<a href="{{ route('bank.file-number', $account) }}">Forget the number</a>@endcan</dd></div>@endif
            </dl>
            @if ($items === [])
                <p>Nothing was outstanding: the bank had shown everything in the books by that day.</p>
            @else
                <table class="amount-table rtable money-lines">
                    <caption class="visually-hidden">What the bank had not shown yet</caption>
                    <thead><tr><th scope="col">Outstanding</th><th scope="col">Date</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($items as $item)
                            <tr>
                                <td class="lead">@if ($item['url'] !== null)<a class="entry-no" href="{{ $item['url'] }}">{{ $item['name'] }}</a>@else{{ $item['name'] }}@endif<span class="m-sub">{{ $item['words'] }}</span></td>
                                <td data-label="Date"><time datetime="{{ $item['date'] }}">{{ Figures::short($item['date']) }}</time></td>
                                <td class="num" data-label="Amount">{{ Settling::plain($item['amount']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            @if ($off === null)
                <p class="sign-rule">Everything else in the books by {{ Figures::words($date) }} counts as settled at the bank. While the start stands, such an entry cannot be reversed or voided, the opening balances among them: that would change what the bank's balance was agreed with.</p>
            @endif
            <div class="cluster form-actions">
                @if ($off === null)
                    <a class="button primary" href="{{ route('bank.account', $account) }}">{{ $name }}'s bank lines</a>
                    @can('reconcile-bank')
                        <a class="button secondary" href="{{ route('bank.import', ['account' => $account->id]) }}">Import a file</a>
                        <a class="button secondary" href="{{ route('bank.lines.create', ['account' => $account->id]) }}">Type a line</a>
                    @endcan
                @else
                    <a class="button secondary" href="{{ route('bank') }}">Back to Bank</a>
                @endif
            </div>
        </section>

        @can('reconcile-bank')
            @if ($off === null)
                <section class="panel" aria-labelledby="bs-off">
                    <div class="panel-heading"><div><p class="eyebrow">What can happen next</p><h2 id="bs-off">Correcting</h2></div></div>
                    @if ($stays === [])
                        <p>A wrong date, balance or tick is corrected by taking the start off and giving another. Nothing posted changes.</p>
                        <div class="cluster form-actions"><a class="button secondary" href="{{ route('bank.starts.take-off', $start) }}">Take the start off</a></div>
                    @else
                        <p>The start cannot be taken off now.</p>
                        <ul class="defs">@foreach ($stays as $refusal)<li>{{ $refusal->sentence }}</li>@endforeach</ul>
                    @endif
                </section>
            @endif
        @endcan
    </div>
@endsection
