@extends('anvil-ui::layouts.app')

{{--
    Receivables and payables by contact (ReportsController@byContact; mockups/books-0.6,
    by-contact).
      report  App\Ledger\Reports\ByContactReport
      date    its date
      withBills  whether bills have a start date
--}}

@use('App\Http\Books\Figures')

@section('title', 'By contact')
@section('heading', 'Reports')

@section('content')
    <p class="page-lead">Who owes the business, and whom it owes, on one date: receivables and payables by contact.</p>
    @include('books.reports.top')
    <div class="stack-lg">
        @include('books.reports.check-notice')
        <form class="report-controls panel-inset" method="get" action="{{ route('reports.by-contact') }}" aria-label="Which date">
            <div class="field"><label for="bc-date">As of</label><input type="date" id="bc-date" name="date" value="{{ $date }}"></div>
            <button type="submit" class="button secondary">Show</button>
            <a class="button secondary push" href="{{ route('reports.by-contact', ['date' => $date, 'format' => 'csv']) }}">Download CSV</a>
        </form>
        <div class="grid-2">
            @foreach (['rec' => ['Owed to you', $report->receivables, 'Receivables'], 'pay' => ['You owe', $report->payables, 'Payables']] as $key => [$heading, $part, $what])
                <section class="panel" aria-labelledby="bc-{{ $key }}">
                    <div class="panel-heading"><div><p class="eyebrow">On {{ Figures::words($date) }}</p><h2 id="bc-{{ $key }}">{{ $heading }}</h2></div></div>
                    @if ($part['rows'] === [])
                        <p>{{ $key === 'rec' ? 'No one owes the business anything on this date.' : 'The business owes no one on this date.' }}</p>
                    @else
                        <table class="amount-table">
                            <caption class="visually-hidden">{{ $what }} by contact on {{ Figures::words($date) }}</caption>
                            <thead><tr><th scope="col">Contact</th><th scope="col" class="num">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($part['rows'] as $row)
                                    <tr><th scope="row">@if ($row['contact_id'] !== null)<a href="{{ route('contacts.show', $row['contact_id']) }}">{{ $row['contact'] }}</a>@else{{ $row['contact'] }}@endif</th><td class="num">{{ Figures::bracketed($row['amount']) }}</td></tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><th scope="row">{{ $part['account'] === null ? 'Total' : 'Total, '.$part['account']->code.' '.$part['account']->name }}</th><td class="num">{{ Figures::bracketed($part['total']) }}</td></tr></tfoot>
                        </table>
                    @endif
                    @if ($key === 'pay' && $withBills)<p class="card-foot"><a href="{{ route('expenses.owed', ['date' => $date]) }}">What you owe</a> has it bill by bill, with when each is due.</p>@endif
                </section>
            @endforeach
        </div>
        <p class="sign-rule">An amount in brackets is on the other side: a credit a customer holds until its next invoice, or money a vendor owes the business. Each total equals its account on the trial balance.</p>
    </div>
@endsection
