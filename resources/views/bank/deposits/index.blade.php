@extends('anvil-ui::layouts.app')

{{--
    The deposits and the returns, the newest first (DepositsController@index; mockups/books-0.9, deposits).
      deposits  a page of App\Models\Deposit
      rows      for each: deposit, date, matched, counts (whether the bank's lines are kept for its day)
      holds     what each holds, in words, by its id
      void      the ids of those that are void, as keys
      funds     the undeposited funds account, or null; waiting: how many payments wait; balance: its balance today
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Models\Deposit')
@use('App\Support\BooksIcons')

@section('title', 'Deposits')
@section('heading', 'Bank')
@section('actions')
    @can('reconcile-bank')<a class="button primary" href="{{ route('bank.deposits.create') }}">New deposit</a>@endcan
@endsection

@section('content')
    <p class="page-lead">Money paid in to a bank account, and payments the bank took back.</p>
    @include('bank.partials.tabs', ['current' => 'bank.deposits'])
    <div class="stack-lg bank">
        @include('bank.partials.news')
        @if ($funds !== null)
            <p class="lock-line">{{ BooksIcons::svg('bank') }}<span>{{ BankPages::account($funds) }}: <strong>{{ Settling::plain($balance->minor()) }}</strong>, {{ $waiting === 0 ? 'nothing waiting' : Figures::count($waiting, 'payment', 'payments').' waiting' }}. <a href="{{ route('bank.undeposited') }}">The waiting list</a></span></p>
        @endif
        <section class="panel" aria-labelledby="dl-h">
            <div class="panel-heading"><div><h2 id="dl-h">Deposits, the newest first</h2></div></div>
            @if ($rows === [])
                <p>None yet. A deposit is what you paid in at the bank as one amount: checks and cash received earlier, interest, or your own money.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Deposits and returns, the newest first</caption>
                    <thead><tr><th scope="col">Number</th><th scope="col">Date</th><th scope="col">Account</th><th scope="col">Holds</th><th scope="col">Bank</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php($deposit = $row['deposit'])
                            <tr @if (isset($void[$deposit->id])) class="is-void" @endif>
                                <td class="lead"><a class="entry-no" href="{{ route('bank.deposits.show', $deposit) }}">{{ $deposit->label() }}</a>@if (isset($void[$deposit->id])) <span class="chip off">Void</span>@endif</td>
                                <td class="full" data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td>
                                <td class="full" data-label="Account">{{ BankPages::account($deposit->account) }}</td>
                                <td class="full" data-label="Holds">{{ $holds[$deposit->id] }}</td>
                                <td class="full" data-label="Bank">@if ($row['matched'])<span class="chip ok">Matched</span>@elseif ($row['counts'] && ! isset($void[$deposit->id])){{ 'Not matched yet' }}@else<span aria-hidden="true">—</span><span class="visually-hidden">Nothing to match</span>@endif</td>
                                <td class="num main-amount" data-label="Amount">{{ Settling::plain($deposit->kind === Deposit::KIND_RETURN ? -$deposit->amount_minor : $deposit->amount_minor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @include('bank.partials.pager', ['what' => 'Deposits', 'first' => $deposits->firstItem(), 'last' => $deposits->lastItem(), 'count' => $deposits->total(), 'page' => $deposits->currentPage(), 'pages' => $deposits->lastPage(), 'address' => static fn (int $page): string => route('bank.deposits', ['page' => $page])])
            @endif
        </section>
    </div>
@endsection
