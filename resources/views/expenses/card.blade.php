@extends('anvil-ui::layouts.app')

{{--
    A card account's page (CardController@show; mockups/books-0.8, BM171 and BM172).
      card            App\Models\LedgerAccount
      today           the date the page is read on
      owed            what is owed on it today (Money)
      monthEnd        the last month end before today
      owedAtMonthEnd  what was owed then (Money)
      lastPaid        App\Models\Transfer, or null
      standing        App\Http\Banking\AccountStanding::of(), or null
      ledger          the general ledger's lines for the dates shown, or null when they can't be read
      before          the day before the dates shown
      from, to        the dates shown (as typed, when they can't be read)
      problems        App\Http\Books\Problems: the dates
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')

@php($name = ExpenseWords::account($card))

@section('title', $name)
@section('eyebrow', 'Accounts')
@section('heading', $name)
@section('actions')
    <div class="chips"><span class="chip">Liability, credit card</span>@if ($card->isRetired())<span class="chip warn">Retired</span>@endif</div>
@endsection

@section('content')
    <p class="page-lead">A card account: a charge on it raises what the card is owed; paying it is a transfer from a bank account. On <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    <div class="stack-lg">
        <div class="stat-strip" role="list">
            <div role="listitem"><p>{{ BooksIcons::svg('expenses', 'stat-icon') }}Owed on <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></p><strong>{{ Figures::money($owed) }}</strong><span class="stat-note">{{ $owed->isNegative() ? 'Below zero: the card owes you' : 'From every entry dated on or before it' }}</span></div>
            <div role="listitem"><p>{{ Icon::svg('lock', 'stat-icon') }}Owed at the last month end</p><strong>{{ Figures::money($owedAtMonthEnd) }}</strong><span class="stat-note">On <time datetime="{{ $monthEnd }}">{{ Figures::short($monthEnd) }}</time></span></div>
            @if ($lastPaid !== null)
                @php($paidOn = Dates::plain((string) $lastPaid->transfer_date))
                <div role="listitem"><p>{{ Icon::svg('check', 'stat-icon') }}Last paid</p><strong class="word"><time datetime="{{ $paidOn }}">{{ Figures::words($paidOn) }}</time></strong><span class="stat-note"><a href="{{ route('expenses.transfers.show', $lastPaid) }}">{{ $lastPaid->label() }}</a>, {{ Settling::words($lastPaid->amount_minor) }}</span></div>
            @endif
        </div>
        @include('bank.partials.standing')

        @can('record-expenses')
            @if (! $card->isRetired())
                <section class="panel" aria-labelledby="pay-card">
                    <div class="panel-heading"><div><p class="eyebrow">Paying it</p><h2 id="pay-card">Pay this card</h2></div></div>
                    <p>Pays the card from a bank account: a transfer, not an expense. The amount starts as the balance owed on the date you pick, such as the statement's closing date.</p>
                    <div class="cluster after-text"><a class="button primary" href="{{ route('expenses.transfers.create', ['card' => $card->id]) }}">Pay this card</a><a class="button secondary" href="{{ route('expenses.create', ['money' => $card->id]) }}">New expense on the card</a></div>
                </section>
            @endif
        @endcan

        @include('books.partials.problems', ['title' => 'The lines can\'t be shown for those dates.'])
        <form class="report-controls panel-inset" method="get" action="{{ route('accounts.card', $card) }}" aria-label="Which dates" novalidate>
            <div class="field"><label for="c-from">From</label><input type="date" id="c-from" name="from" value="{{ $from }}" {!! $problems->attributes('c-from') !!}>@include('books.partials.field-error', ['id' => 'c-from'])</div>
            <div class="field"><label for="c-to">To</label><input type="date" id="c-to" name="to" value="{{ $to }}" {!! $problems->attributes('c-to') !!}>@include('books.partials.field-error', ['id' => 'c-to'])</div>
            <button type="submit" class="button secondary">Show</button>
        </form>

        @if ($ledger !== null)
            <section class="panel" aria-labelledby="card-ledger">
                <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $from }}">{{ Figures::words($from) }}</time> to <time datetime="{{ $to }}">{{ Figures::words($to) }}</time></p><h2 id="card-ledger">Charges, payments and refunds</h2></div></div>
                <table class="amount-table rtable card-lines">
                    <caption class="visually-hidden">{{ $name }}'s lines, with what the card is owed after each</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Entry</th><th scope="col">Memo</th><th scope="col" class="num">Charged</th><th scope="col" class="num">Paid or refunded</th><th scope="col" class="num">Owed</th></tr></thead>
                    <tbody>
                        <tr class="group-row"><td class="full" colspan="5">Owed on <time datetime="{{ $before }}">{{ Figures::words($before) }}</time></td><td class="num" data-label="Owed">{{ Settling::plain($ledger['balance_before']->negated()->minor()) }}</td></tr>
                        @foreach ($ledger['lines'] as $line)
                            <tr><td data-label="Date"><time datetime="{{ $line['date'] }}">{{ Figures::short($line['date']) }}</time></td><td class="lead"><a class="entry-no" href="{{ route('journal.entry', $line['entry_id']) }}">{{ $line['number'] }}</a></td><td class="full" data-label="Memo">{{ $line['memo'] }}</td><td class="num" data-label="Charged">{{ $line['credit']->isZero() ? '' : Settling::plain($line['credit']->minor()) }}</td><td class="num" data-label="Paid or refunded">{{ $line['debit']->isZero() ? '' : Settling::plain($line['debit']->minor()) }}</td><td class="num" data-label="Owed">{{ Settling::plain($line['balance']->negated()->minor()) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($ledger['lines'] === [])<p>Nothing was posted to it in these dates.</p>@endif
                <p class="sign-rule">Every entry on the account, oldest first. A minus under Owed is money the card owes you.</p>
            </section>
        @endif
    </div>
@endsection
