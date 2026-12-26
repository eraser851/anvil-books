@extends('anvil-ui::layouts.app')

{{--
    Expenses, Transfers: money moved between the business's own accounts (TransfersController@index;
    mockups/books-0.8, BM166).
      list      App\Expenses\TransferList::read(), or null when the dates can't be read
      cards     the card accounts that can be paid
      today     the date the list is read on
      problems  App\Http\Books\Problems: the dates
      typed     from, to, void: the filters as asked for
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Support\BooksIcons')

@section('title', 'Transfers')
@section('heading', 'Expenses')
@section('actions')
    @can('record-expenses')
        <a class="button primary" href="{{ route('expenses.transfers.create') }}">Transfer</a>
        @foreach ($cards as $card)
            <a class="button secondary" href="{{ route('expenses.transfers.create', ['card' => $card->id]) }}">{{ count($cards) === 1 ? 'Pay the card' : 'Pay '.ExpenseWords::account($card) }}</a>
        @endforeach
    @endcan
@endsection

@section('content')
    <p class="page-lead">Money moved between your own bank and card accounts, newest first, on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>. A transfer is not an expense and names no vendor.</p>
    @include('expenses.partials.tabs', ['current' => 'expenses.transfers'])
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The list can\'t be shown for those dates.'])

        <form class="report-controls panel-inset" method="get" action="{{ route('expenses.transfers') }}" aria-label="Which transfers">
            <div class="field"><label for="t-from">From</label><input type="date" id="t-from" name="from" value="{{ $typed['from'] }}" {!! $problems->attributes('t-from') !!}>@include('books.partials.field-error', ['id' => 't-from'])</div>
            <div class="field"><label for="t-to">To</label><input type="date" id="t-to" name="to" value="{{ $typed['to'] }}" {!! $problems->attributes('t-to') !!}>@include('books.partials.field-error', ['id' => 't-to'])</div>
            <label class="choice"><input type="checkbox" name="void" value="1" @checked($typed['void'])> Show voids</label>
            <button type="submit" class="button secondary">Show</button>
        </form>

        @if ($list !== null)
            @php
                [$from, $to] = [$typed['from'], $typed['to']];
                $voids = $typed['void'] ? $list['voids'] : 0;
            @endphp
            <section class="panel" aria-labelledby="t-list">
                <div class="panel-heading"><div><p class="eyebrow">@if ($from !== '' && $to !== '')<time datetime="{{ $from }}">{{ Figures::words($from) }}</time> to <time datetime="{{ $to }}">{{ Figures::words($to) }}</time>@elseif ($from !== '')From <time datetime="{{ $from }}">{{ Figures::words($from) }}</time>@elseif ($to !== '')Through <time datetime="{{ $to }}">{{ Figures::words($to) }}</time>@else{{ 'Every date' }}@endif, {{ $typed['void'] ? 'voids shown' : 'voids hidden' }}</p><h2 id="t-list">{{ Figures::count($list['count'], 'transfer', 'transfers') }}@if ($voids > 0), {{ Figures::count($voids, 'void', 'void') }}@endif</h2></div></div>
                @if ($list['rows'] === [])
                    <p>No transfer is recorded{{ $from === '' && $to === '' ? '' : ' for those dates' }}.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Transfers, newest first</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Transfer</th><th scope="col">From</th><th scope="col">To</th><th scope="col">Memo</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($list['rows'] as $row)
                                <tr @if ($row['void_date'] !== null) class="is-void" @endif>
                                    <td data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td>
                                    <td class="lead"><a class="entry-no" href="{{ route('expenses.transfers.show', $row['id']) }}">{{ $row['label'] }}</a>@if ($row['reference'] !== null) <span class="doc-ref">{{ $row['reference'] }}</span>@endif @if ($row['receipts'] > 0)<span class="doc-ref receipt-mark">{{ BooksIcons::svg('clip') }}<span>{{ Figures::count($row['receipts'], 'receipt', 'receipts') }}</span></span>@endif @if ($row['void_date'] !== null)<div class="chips"><span class="chip off">Void {{ Figures::short($row['void_date']) }}</span></div>@endif</td>
                                    <td data-label="From">{{ ExpenseWords::account($row['from']) }}</td>
                                    <td data-label="To">{{ ExpenseWords::account($row['to']) }}</td>
                                    <td class="full" data-label="Memo">{{ $row['memo'] }}</td>
                                    <td class="num main-amount" data-label="Amount">{{ Settling::plain($row['amount']->minor()) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($list['last_page'] > 1)
                        @php($first = ($list['page'] - 1) * App\Expenses\TransferList::PER_PAGE + 1)
                        @php($query = array_filter(['from' => $from, 'to' => $to, 'void' => $typed['void'] ? '1' : ''], static fn (string $value): bool => $value !== ''))
                        <nav class="pager" aria-label="Pages of transfers">
                            <p>Transfers {{ $first }} to {{ $first + count($list['rows']) - 1 }} of {{ $list['count'] }}.</p>
                            <div class="cluster">
                                @if ($list['page'] > 1)
                                    <a class="button secondary small" href="{{ route('expenses.transfers', [...$query, 'page' => $list['page'] - 1]) }}#t-list">Newer</a>
                                @endif
                                @if ($list['page'] < $list['last_page'])
                                    <a class="button secondary small" href="{{ route('expenses.transfers', [...$query, 'page' => $list['page'] + 1]) }}#t-list">Older</a>
                                @endif
                            </div>
                        </nav>
                    @endif
                @endif
                <p class="sign-rule">Paying a card is a transfer from a bank account to the card: it lowers what the card is owed and is not counted as money out, because the charges on the card already were.@if ($typed['void']) A void transfer keeps its number and moves nothing.@elseif ($list['voids'] > 0) {{ 'A void transfer is left out unless voids are shown.' }}@endif</p>
            </section>
        @endif
    </div>
@endsection
