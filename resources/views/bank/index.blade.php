@extends('anvil-ui::layouts.app')

{{--
    Bank (BankController@index; mockups/books-0.9, bank-none, bank and bank-all-matched): each bank and
    card account. "Not paid in yet" (undeposited funds) joins it with the deposits' pages, at the seam below.
      rows     App\Banking\AccountsAtTheBank::all()
      started  those of them with a bank start
      today    the books' day
      books    every account's balance in the books today, by its id
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $toMatch = array_sum(array_column($started, 'to_match'));
    $through = array_unique(array_column($started, 'reconciled_through'));
    $first = $rows[0]['account'] ?? null;
@endphp

@section('title', 'Bank')
@section('heading', 'Bank')
@if ($started !== [])
    @section('actions')
        @can('reconcile-bank')
            <a class="button primary" href="{{ route('bank.import') }}">Import a file</a>
            <a class="button secondary" href="{{ route('bank.lines.create') }}">Type a line</a>
        @endcan
    @endsection
@endif

@section('content')
    <p class="page-lead">{{ $started === [] ? 'The bank\'s side of the story, beside the books\' own: its lines, which recorded items they are, and each statement agreed.' : 'Each account\'s lines from the bank, what is left to match, and how far its statements are agreed.' }}</p>
    @include('bank.partials.tabs', ['current' => 'bank'])
    <div class="stack-lg bank">
        @include('bank.partials.news')
        @if ($started === [])
            <section class="panel empty-state" aria-label="No account is started yet">
                {{ App\Support\BooksIcons::svg('bank') }}
                <p><strong>No account is started yet</strong></p>
                @if ($first === null)
                    <p>There is no bank or credit card account in the chart. Add one under Accounts, then give it a start here.</p>
                    <div class="cluster"><a class="button primary" href="{{ route('accounts') }}">Accounts</a></div>
                @else
                    <p>Give each account a date, the bank's balance on it, and what the bank had not shown yet. From that date Anvil Books keeps the bank's lines and can agree them with the books. The end of the last statement you agreed is the usual date.</p>
                    @can('reconcile-bank')
                        <div class="cluster"><a class="button primary" href="{{ route('bank.starts.create', $first) }}">Start {{ BankPages::account($first) }}</a></div>
                    @endcan
                @endif
            </section>
        @elseif ($toMatch === 0 && count($started) === count($rows) && count($through) === 1 && $through[0] !== null)
            <div class="notice success" role="status"><strong>Every bank line is matched.</strong> <p>{{ count($started) === 1 ? 'The account is' : 'All '.count($started).' accounts are' }} reconciled through {{ Figures::words($through[0]) }}.</p></div>
        @endif

        @if ($rows !== [])
            <section class="panel" aria-labelledby="bk-list">
                <div class="panel-heading"><div><p class="eyebrow">Accounts</p><h2 id="bk-list">Bank and credit card accounts</h2></div></div>
                <table class="amount-table rtable money-lines top">
                    @if ($started === [])
                        <caption class="visually-hidden">Bank and credit card accounts, none started</caption>
                        <thead><tr><th scope="col">Account</th><th scope="col">State</th><th scope="col" class="num">Books, {{ Figures::short($today) }}</th>@can('reconcile-bank')<th scope="col"><span class="visually-hidden">Start</span></th>@endcan</tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="lead">{{ BankPages::account($row['account']) }}</td>
                                    <td class="full" data-label="State"><span class="chip">Not started</span></td>
                                    <td class="num" data-label="Books">{{ BankPages::balance($row['account'], ($books[$row['account']->id] ?? null)?->minor() ?? 0) }}</td>
                                    @can('reconcile-bank')<td><a href="{{ route('bank.starts.create', $row['account']) }}">Start<span class="visually-hidden"> {{ BankPages::account($row['account']) }}</span></a></td>@endcan
                                </tr>
                            @endforeach
                        </tbody>
                    @else
                        <caption class="visually-hidden">Bank and credit card accounts, their lines to match and how far they are reconciled</caption>
                        <thead><tr><th scope="col">Account</th><th scope="col">To match</th><th scope="col">Bank's last balance</th><th scope="col">Reconciled through</th>@can('reconcile-bank')<th scope="col"><span class="visually-hidden">What next</span></th>@endcan</tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php($name = BankPages::account($row['account']))
                                <tr>
                                    @if ($row['start'] === null)
                                        <td class="lead">{{ $name }}</td>
                                        <td class="full" data-label="To match"><span class="chip">Not started</span></td>
                                        <td data-label="Bank's last balance">None yet</td>
                                        <td data-label="Reconciled through">Not yet</td>
                                        @can('reconcile-bank')<td class="full"><a class="button secondary small" href="{{ route('bank.starts.create', $row['account']) }}">Start<span class="visually-hidden">, {{ $name }}</span></a></td>@endcan
                                    @else
                                        <td class="lead"><a href="{{ route('bank.account', $row['account']) }}">{{ $name }}</a>@if ($row['last_four'] !== null)<span class="m-sub">Ending {{ $row['last_four'] }}</span>@endif</td>
                                        <td class="full" data-label="To match">@if ($row['to_match'] > 0)<span class="chip warn">{{ number_format($row['to_match']) }} to match</span>@else<span class="chip ok">None</span>@endif</td>
                                        <td data-label="Bank's last balance"><strong>{{ BankPages::balance($row['account'], $row['balance']['minor']) }}</strong><span class="m-sub"><time datetime="{{ $row['balance']['date'] }}">{{ Figures::short($row['balance']['date']) }}</time></span></td>
                                        <td data-label="Reconciled through">@if ($row['reconciled_through'] !== null)<time datetime="{{ $row['reconciled_through'] }}">{{ Figures::short($row['reconciled_through']) }}</time>@else{{ 'Not yet' }}<span class="m-sub">Started <a href="{{ route('bank.starts.show', $row['start']) }}"><time datetime="{{ Dates::plain($row['start']->start_date) }}">{{ Figures::short(Dates::plain($row['start']->start_date)) }}</time><span class="visually-hidden">, the bank start of {{ $name }}</span></a></span>@endif</td>
                                        {{-- Part B of the screens: "Open" becomes "Match" once a line can be matched there. --}}
                                        @can('reconcile-bank')<td class="full">@if ($row['to_match'] > 0)<a class="button secondary small" href="{{ route('bank.account', $row['account']) }}">Open<span class="visually-hidden">, {{ $name }}</span></a>@else<a class="button secondary small" href="{{ route('bank.import', ['account' => $row['account']->id]) }}">Import a file<span class="visually-hidden">, {{ $name }}</span></a>@endif</td>@endcan
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    @endif
                </table>
            </section>
        @endif

        {{-- Part C of the screens: "Not paid in yet", the payments waiting in undeposited funds, stands here. --}}

        <p class="sign-rule">@if ($started !== [])A card's balance is shown as its statement prints it: "owed" is what you owe the card company. @endif Anvil Books reads files you choose and lines you type. It has no connection to a bank, and nothing here leaves this install.</p>
    </div>
@endsection
