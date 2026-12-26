@extends('anvil-ui::layouts.app')

{{--
    An account's matches (AccountLinesController@matched; mockups/books-0.9, bank-matched), each with "Open" to its
    own page, where it can be taken off.
      list       App\Banking\AccountLines::matched()
      inTheBooks  what each row's match has in the books, by its place (BankPages::inTheBooksOfEach())
      names      people's names by id
      recorders  the names of everyone who made a match that stands
      account, start, toMatchCount, balance, latest
--}}

@use('Anvil\Core\Clock')
@use('App\Banking\AccountLines')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php($name = BankPages::account($account))

@section('title', "{$name}, matched")
@section('eyebrow', 'Bank')
@section('heading', $name)
@section('actions')
    @include('bank.accounts.actions')
@endsection

@section('content')
    <div class="stack-lg bank">
        @include('bank.accounts.head', ['current' => 'bank.account.matched'])
        <section class="panel" aria-labelledby="mt-h">
            <div class="panel-heading"><div><h2 id="mt-h">{{ $list['rows'] === [] ? 'Nothing is matched yet' : 'Matched, the newest first' }}</h2></div></div>
            @if ($list['rows'] === [])
                <p>A bank line that is matched to what is in the books is listed here, with how it came to be.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Matched bank lines of {{ $name }} and what they are in the books</caption>
                    <thead><tr><th scope="col">The bank's line</th><th scope="col">In the books</th><th scope="col">How</th><th scope="col" class="num">Amount</th><th scope="col"><span class="visually-hidden">The match</span></th></tr></thead>
                    <tbody>
                        @foreach ($list['rows'] as $index => $row)
                            @php($on = Clock::local($row['match']->matched_at)->format('Y-m-d'))
                            <tr>
                                <td class="lead">@forelse ($row['bank'] as $line){{ BankPages::words($line) }}<span class="m-sub"><time datetime="{{ Dates::plain($line->line_date) }}">{{ Figures::short(Dates::plain($line->line_date)) }}</time>@if (count($row['bank']) > 1), {{ Settling::plain($line->amount_minor) }}@endif</span>@empty{{ 'No bank line' }}<span class="m-sub">These cancel each other in the books, so the bank never shows them.</span>@endforelse</td>
                                <td class="full" data-label="In the books">@include('bank.accounts.books', ['items' => $inTheBooks[$index]])</td>
                                <td class="full" data-label="How">{{ BankPages::how($row['match']) }}<span class="m-sub"><time datetime="{{ $on }}">{{ Figures::short($on) }}</time>@if (isset($names[$row['match']->matched_by])), {{ $names[$row['match']->matched_by] }}@endif</span></td>
                                <td class="num main-amount" data-label="Amount">{{ Settling::plain($row['amount']) }}</td>
                                <td class="act"><a href="{{ route('bank.matches.show', $row['match']) }}">Open<span class="visually-hidden"> the match{{ $row['bank'] === [] ? ' of '.implode(' and ', array_column($inTheBooks[$index], 'name')) : BankPages::which(...$row['bank']) }}</span></a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @php($first = ($list['page'] - 1) * AccountLines::PER_PAGE + 1)
                @include('bank.partials.pager', ['what' => 'Matches', 'first' => $first, 'last' => $first + count($list['rows']) - 1, 'count' => $list['count'], 'page' => $list['page'], 'pages' => $list['last_page'], 'address' => static fn (int $page): string => route('bank.account.matched', [$account, 'page' => $page])])
                <p class="sign-rule">{{ Figures::count($list['count'], 'match', 'matches') }}, {{ Figures::count($list['lines'], 'bank line', 'bank lines') }}.@if ($recorders !== []) Each was confirmed or recorded by {{ implode(' or ', $recorders) }}.@endif</p>
            @endif
        </section>
    </div>
@endsection
