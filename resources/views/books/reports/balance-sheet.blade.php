@extends('anvil-ui::layouts.app')

{{--
    The balance sheet (ReportsController@balanceSheet; mockups/books-0.6, balance-sheet).
      report    App\Ledger\Reports\BalanceSheetReport
      date      its date
      business  the business's name
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Books\Groups')

@section('title', 'Balance sheet')
@section('heading', 'Reports')

@section('content')
    <p class="page-lead">A <span class="term">balance sheet</span> shows what the business owns, what it owes, and the owner's stake, on one date.</p>
    @include('books.reports.top')
    <div class="stack-lg">
        @include('books.reports.check-notice')
        <form class="report-controls panel-inset" method="get" action="{{ route('reports.balance-sheet') }}" aria-label="Which date">
            <div class="field"><label for="bs-date">As of</label><input type="date" id="bs-date" name="date" value="{{ $date }}"></div>
            <button type="submit" class="button secondary">Show</button>
            <a class="button secondary push" href="{{ route('reports.balance-sheet', ['date' => $date, 'format' => 'csv']) }}">Download CSV</a>
        </form>
        <section class="panel" aria-labelledby="bs-h">
            <div class="statement">
                <div class="statement-head"><p class="business">{{ $business }}</p><h2 class="title" id="bs-h">Balance sheet</h2><p class="when"><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></p></div>
                <table>
                    <caption class="visually-hidden">Balance sheet on {{ Figures::words($date) }}</caption>
                    <thead><tr><th scope="col"><span class="visually-hidden">Line</span></th><th scope="col" class="num">Amount</th></tr></thead>
                    @foreach (['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity'] as $type => $heading)
                        <tbody>
                            <tr class="st-section"><th scope="rowgroup" colspan="2">{{ $heading }}</th></tr>
                            @foreach ($report->sections[$type] ?? [] as $subtype => $group)
                                <tr class="st-group"><th scope="rowgroup" colspan="2">{{ Groups::label($subtype) }}</th></tr>
                                @foreach ($group['rows'] as $row)
                                    <tr class="st-line"><th scope="row"><span class="code">{{ $row['account']->code }}</span> {{ $row['account']->name }}</th><td class="num">{{ Figures::bracketed($row['amount']) }}</td></tr>
                                @endforeach
                            @endforeach
                            @if ($type === 'asset')
                                <tr class="st-total"><th scope="row">Total assets</th><td class="num">{{ Figures::bracketed($report->totalAssets) }}</td></tr>
                            @elseif ($type === 'liability')
                                <tr class="st-sub"><th scope="row">Total liabilities</th><td class="num">{{ Figures::bracketed($report->totalLiabilities) }}</td></tr>
                            @else
                                <tr class="st-group"><th scope="rowgroup" colspan="2">Earnings</th></tr>
                                <tr class="st-line"><th scope="row">Retained earnings <span class="st-note">worked out: earlier years' net income</span></th><td class="num">{{ Figures::bracketed($report->retainedEarnings) }}</td></tr>
                                <tr class="st-line"><th scope="row">Net income this year</th><td class="num">{{ Figures::bracketed($report->netIncomeThisYear) }}</td></tr>
                                <tr class="st-sub"><th scope="row">Total equity</th><td class="num">{{ Figures::bracketed($report->totalEquity) }}</td></tr>
                                <tr class="st-total st-grand"><th scope="row">Total liabilities and equity</th><td class="num">{{ Figures::bracketed($report->totalLiabilitiesAndEquity()) }}</td></tr>
                            @endif
                        </tbody>
                    @endforeach
                </table>
                @if ($report->balances())
                    <p class="equation">{{ Icon::svg('check') }}<span>Assets equal liabilities plus equity: <strong>{{ Figures::bracketed($report->totalAssets) }}</strong> = <strong>{{ Figures::bracketed($report->totalLiabilitiesAndEquity()) }}</strong></span></p>
                @else
                    <p class="equation">{{ Icon::svg('alert') }}<span>Assets and liabilities plus equity differ: <strong>{{ Figures::bracketed($report->totalAssets) }}</strong> and <strong>{{ Figures::bracketed($report->totalLiabilitiesAndEquity()) }}</strong>. Run the ledger check.</span></p>
                @endif
                <p class="sign-rule">Amounts are shown on each account's normal side. An amount in brackets is on the other side: accumulated depreciation and owner's draws, which count down, and a loss. Retained earnings are worked out on every date and never posted@if ($report->earlierYearsNetIncome->isZero()): there is no earlier year's net income yet@endif.</p>
            </div>
        </section>
    </div>
@endsection
