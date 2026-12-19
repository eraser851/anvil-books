@extends('anvil-ui::layouts.app')

{{--
    The journal (JournalController@index; mockups/books-0.6, journal).
      report    App\Ledger\Reports\JournalReport
      accounts  list of [id, label], every account
      sources   entry id => its registered source (App\Ledger\EntrySources): before, name, url
--}}

@use('App\Http\Books\Figures')

@section('title', 'Journal')
@section('heading', 'Journal')
@section('actions')
    @can('post-entries')
        <a class="button primary" href="{{ route('journal.create') }}">New journal entry</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">Every posted entry, in date order. An <span class="term">entry</span> is one dated event with two or more lines; once posted it is final.</p>
    @include('books.journal.tabs', ['current' => 'entries'])
    <div class="stack-lg">
        <form class="report-controls panel-inset" method="get" action="{{ route('journal') }}" aria-label="Which entries">
            <div class="field"><label for="j-from">From</label><input type="date" id="j-from" name="from" value="{{ $report->from }}"></div>
            <div class="field"><label for="j-to">To</label><input type="date" id="j-to" name="to" value="{{ $report->to }}"></div>
            <div class="field wide"><label for="j-account">Account</label><select id="j-account" name="account">
                <option value="">All accounts</option>
                @foreach ($accounts as [$id, $label])
                    <option value="{{ $id }}" @selected($report->accountId === $id)>{{ $label }}</option>
                @endforeach
            </select></div>
            <button type="submit" class="button secondary">Show</button>
            <a class="button secondary push" href="{{ route('journal.export', array_filter(['from' => $report->from, 'to' => $report->to, 'account' => $report->accountId])) }}">Download CSV</a>
        </form>

        <section class="panel" aria-labelledby="j-list">
            <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $report->from }}">{{ Figures::words($report->from) }}</time> to <time datetime="{{ $report->to }}">{{ Figures::words($report->to) }}</time></p><h2 id="j-list">{{ Figures::count(count($report->entries), 'entry', 'entries') }}</h2></div></div>
            @if ($report->entries === [])
                <p>No entries are dated between these dates{{ $report->accountId !== null ? ' on this account' : '' }}.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Entries dated from {{ Figures::words($report->from) }} to {{ Figures::words($report->to) }}</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Number</th><th scope="col">Memo</th><th scope="col">Source</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($report->entries as $entry)
                            <tr>
                                <td data-label="Date"><time datetime="{{ $entry['date'] }}">{{ Figures::short($entry['date']) }}</time></td>
                                <td class="lead-cell" data-label="Number"><a class="entry-no" href="{{ route('journal.entry', $entry['id']) }}">{{ $entry['number'] }}</a></td>
                                <td class="full" data-label="Memo">{{ $entry['memo'] }}@if ($entry['reverses'] !== null || $entry['reversed_by'] !== null)<div class="chips">@if ($entry['reverses'] !== null)<span class="chip accent">Reverses <a class="entry-no" href="{{ route('journal.entry', $entry['entry']->reverses_entry_id) }}">{{ $entry['reverses'] }}</a></span>@endif @if ($entry['reversed_by'] !== null)<span class="chip warn">Reversed by {{ $entry['reversed_by'] }}</span>@endif</div>@endif</td>
                                @php($source = $sources[$entry['id']] ?? null)
                                <td data-label="Source">@if ($source !== null){{ $source['before'] }} @if ($source['url'] !== null)<a class="entry-no" href="{{ $source['url'] }}">{{ $source['name'] }}</a>@else{{ $source['name'] }}@endif @else{{ match (true) { $entry['kind'] === 'opening' => 'Opening balances', $entry['reverses'] !== null => 'Reversal of '.$entry['reverses'], default => 'Journal entry' } }}@endif</td>
                                <td class="num" data-label="Amount">{{ $entry['total']->plain() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <p class="sign-rule">The amount is the entry's debits, which equal its credits. Reversals are entries of their own; the entry they reverse stays as posted.</p>
        </section>
    </div>
@endsection
