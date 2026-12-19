@extends('anvil-ui::layouts.app')

{{--
    The income statement (ReportsController@incomeStatement; mockups/books-0.6,
    income-statement).
      report    App\Ledger\Reports\IncomeStatementReport
      business  the business's name
--}}

@use('App\Http\Books\Figures')
@use('App\Ledger\Reports\IncomeStatement')

@section('title', 'Income statement')
@section('heading', 'Reports')

@section('content')
    <p class="page-lead">An <span class="term">income statement</span> shows what the business earned and spent between two dates, and the net income that leaves.</p>
    @include('books.reports.top')
    <div class="stack-lg">
        @include('books.reports.check-notice')
        <form class="report-controls panel-inset" method="get" action="{{ route('reports.income-statement') }}" aria-label="Which dates">
            <div class="field"><label for="is-from">From</label><input type="date" id="is-from" name="from" value="{{ $report->from }}"></div>
            <div class="field"><label for="is-to">To</label><input type="date" id="is-to" name="to" value="{{ $report->to }}"></div>
            <button type="submit" class="button secondary">Show</button>
            <a class="button secondary push" href="{{ route('reports.income-statement', ['from' => $report->from, 'to' => $report->to, 'format' => 'csv']) }}">Download CSV</a>
        </form>
        <section class="panel" aria-labelledby="is-h">
            <div class="statement">
                <div class="statement-head"><p class="business">{{ $business }}</p><h2 class="title" id="is-h">Income statement</h2><p class="when"><time datetime="{{ $report->from }}">{{ Figures::words($report->from) }}</time> to <time datetime="{{ $report->to }}">{{ Figures::words($report->to) }}</time></p></div>
                <table>
                    <caption class="visually-hidden">Income statement, {{ Figures::words($report->from) }} to {{ Figures::words($report->to) }}</caption>
                    <thead><tr><th scope="col"><span class="visually-hidden">Line</span></th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach (IncomeStatement::PARTS as $part => $name)
                            @php($section = $report->parts[$part])
                            @if ($section['rows'] !== [] || in_array($part, ['income', 'expense'], true))
                                <tr class="st-section"><th scope="rowgroup" colspan="2">{{ $name }}</th></tr>
                                @foreach ($section['rows'] as $row)
                                    <tr class="st-line flat"><th scope="row"><span class="code">{{ $row['account']->code }}</span> {{ $row['account']->name }}</th><td class="num">{{ Figures::bracketed($row['amount']) }}</td></tr>
                                @endforeach
                                <tr class="st-sub"><th scope="row">Total {{ mb_strtolower($name) }}</th><td class="num">{{ Figures::bracketed($section['total']) }}</td></tr>
                            @endif
                            @if ($part === 'cost_of_sales' && $report->showsGrossProfit)
                                <tr class="st-total"><th scope="row">Gross profit</th><td class="num">{{ Figures::bracketed($report->grossProfit) }}</td></tr>
                            @endif
                        @endforeach
                        <tr class="st-total st-grand"><th scope="row">Net income</th><td class="num">{{ Figures::bracketed($report->netIncome) }}</td></tr>
                    </tbody>
                </table>
                <p class="sign-rule">Amounts are shown on each account's normal side. An amount in brackets is on the other side, and a net income in brackets is a loss.@if ($report->showsGrossProfit) Gross profit is income less cost of sales.@endif The figures read the year's own accounts: closing the year moves nothing out of them.</p>
            </div>
        </section>
    </div>
@endsection
