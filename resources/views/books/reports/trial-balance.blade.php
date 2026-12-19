@extends('anvil-ui::layouts.app')

{{--
    The trial balance (ReportsController@trialBalance; mockups/books-0.6, trial-balance,
    trial-balance-2027, trial-balance-check-failed).
      report       App\Ledger\Reports\TrialBalanceReport
      date         its date
      business     the business's name
      failedCheck  the last ledger check, when it found a fault
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')

@section('title', 'Trial balance')
@section('heading', 'Reports')

@section('content')
    <p class="page-lead">A <span class="term">trial balance</span> lists every account's balance on one date, in a Debit or a Credit column. If the ledger is whole, the two columns total the same.</p>
    @include('books.reports.top')
    <div class="stack-lg">
        @include('books.reports.check-notice')
        <form class="report-controls panel-inset" method="get" action="{{ route('reports') }}" aria-label="Which date">
            <div class="field"><label for="tb-date">As of</label><input type="date" id="tb-date" name="date" value="{{ $date }}"></div>
            <button type="submit" class="button secondary">Show</button>
            <a class="button secondary push" href="{{ route('reports', ['date' => $date, 'format' => 'csv']) }}">Download CSV</a>
        </form>
        <section class="panel statement-panel" aria-labelledby="tb-h">
            <div class="statement-head"><p class="business">{{ $business }}</p><h2 class="title" id="tb-h">Trial balance</h2><p class="when"><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></p></div>
            <table class="amount-table">
                <caption class="visually-hidden">Trial balance on {{ Figures::words($date) }}</caption>
                <thead><tr><th scope="col">Account</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th></tr></thead>
                <tbody>
                    @foreach ($report->rows as $row)
                        <tr @if ($row['worked_out']) class="worked-out" @endif><th scope="row">@if ($row['account'] !== null)<a href="{{ route('reports.ledger', ['account' => $row['account']->id, 'from' => $report->yearStart, 'to' => $date]) }}"><span class="code">{{ $row['code'] }}</span> {{ $row['name'] }}</a>@else<span class="code">{{ $row['code'] }}</span> {{ $row['name'] }}@endif</th><td class="num">{{ Figures::cell($row['debit']) }}</td><td class="num">{{ Figures::cell($row['credit']) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="total-row"><th scope="row">Totals</th><td class="num">{{ $report->debitTotal->plain() }}</td><td class="num">{{ $report->creditTotal->plain() }}</td></tr></tfoot>
            </table>
            @if ($report->balances())
                <p class="equation">{{ Icon::svg('check') }}<span>Debits equal credits: <strong>{{ $report->debitTotal->plain() }}</strong> each side.</span></p>
            @else
                <p class="equation">{{ Icon::svg('alert') }}<span>Debits and credits differ: <strong>{{ $report->debitTotal->plain() }}</strong> and <strong>{{ $report->creditTotal->plain() }}</strong>. Run the ledger check.</span></p>
            @endif
            @php
                $year = substr($report->yearStart, 5, 2) === '01' ? substr($report->yearStart, 0, 4) : 'the fiscal year';
                $retained = collect($report->rows)->firstWhere('worked_out', true);
            @endphp
            <p class="sign-rule">Each account's balance is in the column of the side it stands on: debit or credit. The two columns must total the same. Income and expense accounts show {{ $year }} from {{ Figures::words($report->yearStart) }}.@if ($retained !== null && ! $report->retainedEarnings['earlier_years']->isZero()) {{ $retained['code'] }} {{ $retained['name'] }} is worked out (earlier years' net income, {{ Figures::money($report->retainedEarnings['earlier_years']) }}): nothing is posted to it, and no closing entry is written.@endif</p>
        </section>
    </div>
@endsection
