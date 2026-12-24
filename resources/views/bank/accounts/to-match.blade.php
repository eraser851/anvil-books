@extends('anvil-ui::layouts.app')

{{--
    An account's lines to match (AccountLinesController@toMatch; mockups/books-0.9, match): for now the bank's
    lines alone. Part B of the screens puts the suggestions in, above this list, with the same row.
      list  App\Banking\AccountLines::toMatch()
      account, start, toMatchCount, balance, reconciledThrough
--}}

@use('App\Banking\AccountLines')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')

@php($name = BankPages::account($account))

@section('title', "{$name}, to match")
@section('eyebrow', 'Bank')
@section('heading', $name)
@section('actions')
    @include('bank.accounts.actions')
@endsection

@section('content')
    <div class="stack-lg bank">
        @include('bank.accounts.head', ['current' => 'bank.account'])
        {{-- Part B of the screens: "More than one possible", "Suggested matches" and "A rule suggests" stand here, each a panel with a .match-list of bank.accounts.row. --}}
        <section class="panel" aria-labelledby="m-lines">
            <div class="panel-heading"><div><p class="eyebrow">To match</p><h2 id="m-lines">{{ $list['count'] === 0 ? 'Nothing to match' : Figures::count($list['count'], 'bank line', 'bank lines') }}</h2>@if ($list['count'] > 0)<p class="help">The oldest first. Each is still to be matched to what is in the books.</p>@endif</div></div>
            @if ($list['rows'] === [])
                <p>Every line the bank has shown for {{ $name }} is matched, or none has been brought in yet.</p>
            @else
                <ul class="match-list one-col">
                    @foreach ($list['rows'] as $line)
                        @include('bank.accounts.row', ['bank' => [$line]])
                    @endforeach
                </ul>
                @php($first = ($list['page'] - 1) * AccountLines::PER_PAGE + 1)
                @include('bank.partials.pager', ['what' => 'Lines', 'first' => $first, 'last' => $first + count($list['rows']) - 1, 'count' => $list['count'], 'page' => $list['page'], 'pages' => $list['last_page'], 'address' => static fn (int $page): string => route('bank.account', [$account, 'page' => $page])])
                <p class="sign-rule">A minus is money out of the account{{ BankPages::isCard($account) ? ': on a card, a charge' : ', as the bank writes it' }}. A line can wait as long as you like; only a statement's end needs every line matched.</p>
            @endif
        </section>
    </div>
@endsection
