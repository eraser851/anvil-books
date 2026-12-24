{{--
    What the three tabs of an account's bank page have above them (mockups/books-0.9, kit.cjs, accountTabs and
    standing): the tabs, what was just done, and where the account stands.
      current            the route name of the tab
      account, start, toMatchCount, balance, latest  as AccountLinesController gives them
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')
@php
    $accountTabs = ['bank.account' => "To match ({$toMatchCount})", 'bank.account.matched' => 'Matched', 'bank.account.lines' => 'All lines'];
    $startedOn = Dates::plain($start->start_date);
@endphp
<nav class="subnav account-tabs" aria-label="{{ BankPages::account($account) }}"><ul class="tabs">
    @foreach ($accountTabs as $tabRoute => $tabLabel)
        <li><a href="{{ route($tabRoute, $account) }}" @if ($current === $tabRoute) aria-current="page" @endif>{{ $tabLabel }}</a></li>
    @endforeach
</ul></nav>
@include('bank.partials.news')
@if (($news = session('bank_typed')) !== null)
    <div class="notice {{ $news['again'] ? 'info' : 'success' }}" role="status"><strong>{{ $news['again'] ? 'This form was sent already.' : 'The line is added.' }}</strong> <p>{{ $news['again'] ? 'The line was added once.' : 'Nothing was posted: it is to match.' }} <a href="{{ route('bank.imports.show', $news['id']) }}">See it</a></p></div>
@endif
<p class="lock-line">{{ BooksIcons::svg('bank') }}<span>The bank's balance on <time datetime="{{ $balance['date'] }}">{{ Figures::words($balance['date']) }}</time>: <strong>{{ BankPages::balanceWords($account, $balance['minor']) }}</strong>. @if ($latest !== null)Reconciled through <a href="{{ route('bank.statements.show', $latest) }}"><time datetime="{{ Dates::plain($latest->end_date) }}">{{ Figures::words(Dates::plain($latest->end_date)) }}</time><span class="visually-hidden">, the statement's report</span></a>.@else{{ 'Bank lines are kept from after' }} <a href="{{ route('bank.starts.show', $start) }}">the bank start of <time datetime="{{ $startedOn }}">{{ Figures::words($startedOn) }}</time></a>; no statement is reconciled yet.@endif</span></p>
