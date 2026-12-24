@extends('anvil-ui::layouts.app')

{{--
    The general ledger of one account (ReportsController@generalLedger; mockups/books-0.6,
    ledger and ledger-empty). On a phone each line is two short rows (rtable dense).
      report    App\Ledger\Reports\GeneralLedgerReport, for one account
      account   App\Models\LedgerAccount
      accounts  list of [id, label], every account
      from, to  the dates
      standing  App\Http\Banking\AccountStanding::of(), or null
--}}

@use('App\Http\Books\Figures')
@use('App\Ledger\Chart')
@use('App\Ledger\Reports\Earnings')

@section('title', 'General ledger')
@section('heading', 'Reports')

@section('content')
    <p class="page-lead">The <span class="term">general ledger</span> lists every line on one account between two dates, with the balance after each.</p>
    @include('books.reports.top')
    <div class="stack-lg">
        @include('books.reports.check-notice')
        @php
            $ledger = $report->ledgers[0] ?? null;
            $query = ['account' => $account?->id, 'from' => $from, 'to' => $to];
        @endphp
        <form class="report-controls panel-inset" method="get" action="{{ route('reports.ledger') }}" aria-label="Which account and dates">
            <div class="field wide"><label for="gl-acc">Account</label><select id="gl-acc" name="account">
                @foreach ($accounts as [$id, $label])
                    <option value="{{ $id }}" @selected($account?->id === $id)>{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="field"><label for="gl-from">From</label><input type="date" id="gl-from" name="from" value="{{ $from }}"></div>
            <div class="field"><label for="gl-to">To</label><input type="date" id="gl-to" name="to" value="{{ $to }}"></div>
            <button type="submit" class="button secondary">Show</button>
            @if ($ledger !== null && $ledger['lines'] !== [])
                <a class="button secondary push" href="{{ route('reports.ledger', $query + ['format' => 'csv']) }}">Download CSV</a>
            @endif
        </form>
        @include('bank.partials.standing')

        @if ($ledger === null || $ledger['lines'] === [])
            <section class="panel empty-state" aria-label="Nothing posted to this account between these dates">
                <p><strong>Nothing posted to this account between these dates</strong></p>
                <p>{{ $account?->code }} {{ $account?->name }} has no lines from {{ Figures::words($from) }} to {{ Figures::words($to) }}. Its balance is {{ $ledger === null ? '0.00' : Figures::bracketed(Earnings::onItsSide($account, $ledger['balance_after'])) }}.</p>
            </section>
        @else
            @php($onSide = fn ($signed) => Figures::bracketed(Earnings::onItsSide($account, $signed)))
            <section class="panel" aria-labelledby="gl-h">
                <div class="statement-head"><p class="business">{{ $business }}</p><h2 class="title" id="gl-h">General ledger: {{ $account->code }} {{ $account->name }}</h2><p class="when"><time datetime="{{ $from }}">{{ Figures::words($from) }}</time> to <time datetime="{{ $to }}">{{ Figures::words($to) }}</time></p></div>
                <table class="amount-table rtable dense gl-table">
                    <caption class="visually-hidden">{{ $account->code }} {{ $account->name }}, every line from {{ Figures::words($from) }} to {{ Figures::words($to) }} with the running balance</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Number</th><th scope="col">Memo</th><th scope="col">Contact</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th><th scope="col" class="num">Balance</th></tr></thead>
                    <tbody>
                        <tr class="group-row"><th scope="row" colspan="6">Balance before {{ Figures::words($from) }}</th><td class="num">{{ $onSide($ledger['balance_before']) }}</td></tr>
                        @foreach ($ledger['lines'] as $line)
                            @if ($line['year_start'])
                                <tr class="group-row"><th scope="row" colspan="7">A new fiscal year: {{ $account->name }} counts from zero again</th></tr>
                            @endif
                            <tr>
                                <td data-label="Date"><time datetime="{{ $line['date'] }}">{{ Figures::short($line['date']) }}</time></td>
                                <td class="lead-cell" data-label="Number"><a class="entry-no" href="{{ route('journal.entry', $line['entry_id']) }}">{{ $line['number'] }}</a></td>
                                <td class="full" data-label="Memo">{{ $line['memo'] }}@if ($line['line_memo'] !== null && $line['line_memo'] !== '') ({{ $line['line_memo'] }})@endif</td>
                                <td data-label="Contact" class="full inline-label">{{ $line['contact'] }}</td>
                                <td class="num" data-label="Debit">{{ Figures::cell($line['debit']) }}</td>
                                <td class="num" data-label="Credit">{{ Figures::cell($line['credit']) }}</td>
                                <td class="num bal" data-label="Balance">{{ $onSide($line['balance']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full" colspan="6">Balance on {{ Figures::words($to) }}</td><td class="num" data-label="Balance">{{ $onSide($ledger['balance_after']) }}</td></tr></tfoot>
                </table>
                @php($grows = $account->normalSide() === 'debit')
                <p class="sign-rule">{{ Figures::count(count($ledger['lines']), 'line', 'lines') }}. {{ $account->name }} is {{ Chart::aType($account->type) }}{{ $account->contra ? ' that counts down' : '' }}: a {{ $grows ? 'debit' : 'credit' }} adds to it and a {{ $grows ? 'credit' : 'debit' }} takes from it. A balance on the other side would be in brackets.</p>
            </section>
        @endif
    </div>
@endsection
