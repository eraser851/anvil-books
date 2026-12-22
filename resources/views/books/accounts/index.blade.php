@extends('anvil-ui::layouts.app')

{{--
    The chart of accounts (AccountsController@index; mockups/books-0.6, accounts).
      sections   type => heading, rows (account, debit, credit, worked_out)
      today      the balances' date
      yearStart  the start of the fiscal year (income and expense count from it)
      retained   the retained earnings account, or null
--}}

@use('Anvil\Core\Clock')
@use('App\Http\Books\Figures')
@use('App\Ledger\Chart')

@section('title', 'Accounts')
@section('heading', 'Accounts')
@section('actions')
    @can('manage-chart')
        <a class="button secondary" href="{{ route('accounts.import') }}">Import a chart</a><a class="button primary" href="{{ route('accounts.create') }}">Add an account</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">The <span class="term">chart of accounts</span>: every place money is tracked, by type. Balances on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>; income and expense count from <time datetime="{{ $yearStart }}">{{ Figures::words($yearStart) }}</time>, the start of the fiscal year.</p>
    @include('books.accounts.tabs', ['current' => 'chart'])
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif

        @foreach ($sections as $type => $section)
            @continue($section['rows'] === [])
            <section class="panel" aria-labelledby="type-{{ $type }}">
                <div class="panel-heading"><div><p class="eyebrow">{{ Figures::count(count($section['rows']), 'account', 'accounts') }}</p><h2 id="type-{{ $type }}">{{ $section['heading'] }}</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">{{ $section['heading'] }}: code, name, subtype and balance</caption>
                    <thead><tr><th scope="col">Account</th><th scope="col">Subtype</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th></tr></thead>
                    <tbody>
                        @foreach ($section['rows'] as $row)
                            @php($account = $row['account'])
                            <tr @class(['worked-out' => $row['worked_out']])>
                                <td class="lead">@can('manage-chart')<a href="{{ route('accounts.edit', $account) }}"><span class="code">{{ $account->code }}</span> {{ $account->name }}</a>@else<span class="code">{{ $account->code }}</span> {{ $account->name }}@endcan
                                    @if ($account->role !== null || $account->contra || $account->retired_at !== null)
                                        <div class="chips">
                                            @if ($account->role !== null)<span class="chip accent">Role: {{ Chart::ROLE_LABELS[$account->role] ?? $account->role }}</span>@endif
                                            @if ($account->contra)<span class="chip">Counts down</span>@endif
                                            @if ($account->retired_at !== null)<span class="chip warn">Retired {{ Figures::short(Clock::local($account->retired_at)->format('Y-m-d')) }}</span>@endif
                                        </div>
                                    @endif
                                </td>
                                <td data-label="Subtype" class="full inline-label">@if ($account->subtype === 'credit_card')<a href="{{ route('accounts.card', $account) }}">{{ Chart::SUBTYPE_LABELS[$account->subtype] }}<span class="visually-hidden">: what {{ $account->code }} {{ $account->name }} is owed</span></a>@else{{ Chart::SUBTYPE_LABELS[$account->subtype] ?? $account->subtype }}@endif</td>
                                <td class="num" data-label="Debit">{{ Figures::cell($row['debit']) }}</td>
                                <td class="num" data-label="Credit">{{ Figures::cell($row['credit']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endforeach

        <p class="sign-rule">An empty cell is no balance.@if ($retained !== null) {{ $retained->code }} {{ $retained->name }} is worked out: nothing is posted to it, and it holds the net income of every earlier year.@endif An account with lines is never deleted; one with no balance can be retired.</p>
    </div>
@endsection
