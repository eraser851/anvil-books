@extends('anvil-ui::layouts.app')

{{--
    Expenses, Year totals: paid to vendors in a calendar year (YearTotalsController; mockups/books-0.8,
    BM181 and BM182). What it says about tax is the plan's own sentence (App\Expenses\PaidToVendors)
    and nothing more: no form is named, and no amount from which one would be needed.
      totals    PaidToVendors::in(), or null when the year can't be read
      today     the date it is read on; thisYear, that date's
      years     the years offered, newest first
      withBills  whether bills have a start date: their payments count too
      problems  App\Http\Books\Problems: the year
--}}

@use('App\Expenses\PaidToVendors')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@section('title', 'Year totals')
@section('heading', 'Expenses')

@section('content')
    <p class="page-lead">Each vendor's total paid in a calendar year, by bank and by card, from your {{ $withBills ? 'expenses, payments of bills, refunds and tax payments' : 'expense, refund and tax payment documents' }}.</p>
    @include('expenses.partials.tabs', ['current' => 'expenses.totals'])
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The totals can\'t be shown for that year.'])
        <form class="report-controls panel-inset" method="get" action="{{ route('expenses.totals') }}" aria-label="Which year">
            <div class="field"><label for="py-year">Year</label><select id="py-year" name="year" {!! $problems->attributes('py-year') !!}>
                @foreach ($years as $year)
                    <option value="{{ $year }}" @selected($year === ($totals['year'] ?? $thisYear))>{{ $year }}</option>
                @endforeach
            </select>@include('books.partials.field-error', ['id' => 'py-year'])</div>
            <button type="submit" class="button secondary">Show</button>
            @if ($totals !== null && $totals['rows'] !== [])
                <a class="button secondary push" href="{{ route('expenses.totals', ['year' => $totals['year'], 'format' => 'csv']) }}">Download CSV</a>
            @endif
        </form>

        @if ($totals !== null)
            <section class="panel" aria-labelledby="py-h">
                <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $totals['from'] }}">{{ Figures::words($totals['from']) }}</time> to <time datetime="{{ $totals['to'] }}">{{ Figures::words($totals['to']) }}</time>, as it stands on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time></p><h2 id="py-h">Paid to vendors in {{ $totals['year'] }}</h2></div></div>
                @if ($totals['rows'] === [])
                    <p>No expense, {{ $withBills ? 'payment of bills, ' : '' }}refund or tax payment that counts is dated in {{ $totals['year'] }}. Spending recorded by journal entry is not counted here.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Paid to each vendor in {{ $totals['year'] }}, by bank and by card</caption>
                        <thead><tr><th scope="col">Vendor</th><th scope="col" class="num">By bank</th><th scope="col" class="num">By card</th><th scope="col" class="num">Total</th></tr></thead>
                        <tbody>
                            @foreach ($totals['rows'] as $row)
                                <tr><td class="lead">@if ($row['contact_id'] === null){{ PaidToVendors::NO_VENDOR }}@else<a href="{{ route('expenses.vendors.show', ['contact' => $row['contact_id'], 'from' => $totals['from'], 'to' => $totals['to']]) }}">{{ $row['vendor'] }}</a>@endif</td><td class="num" data-label="By bank">{{ Settling::plain($row['by_bank']->minor()) }}</td><td class="num" data-label="By card">{{ Settling::plain($row['by_card']->minor()) }}</td><td class="num main-amount" data-label="Total">{{ Settling::plain($row['total']->minor()) }}</td></tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><td class="full">Total</td><td class="num" data-label="By bank">{{ Settling::plain($totals['by_bank']->minor()) }}</td><td class="num" data-label="By card">{{ Settling::plain($totals['by_card']->minor()) }}</td><td class="num main-amount" data-label="Total">{{ Settling::plain($totals['total']->minor()) }}</td></tr></tfoot>
                    </table>
                @endif
                <p class="after-text">{{ PaidToVendors::SENTENCE }}</p>
                <p class="sign-rule">A refund lowers its vendor's total; a void document counts nothing.@if ($withBills) A bill counts in the year it is paid, not the year it is dated.@endif By bank is paid from or into a bank account, by card a card account. {{ PaidToVendors::NOT_COUNTED }}</p>
                <p class="sign-rule">A year's total can still change: voiding one of its documents lowers it, even when the void is dated in a later year. If you gave a total to someone, look at it again after such a void.</p>
            </section>
        @endif
    </div>
@endsection
