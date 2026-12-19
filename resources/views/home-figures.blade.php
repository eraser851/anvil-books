@extends('anvil-ui::layouts.app')

{{--
    Home once entries are posted (HomeController; mockups/books-0.6, home).
      today          today's date
      closedThrough  the lock date, or null
      lastChange     the newest App\Models\LockChange, or null
      yearClosed     the year the lock date closed, when its last change was that year's close
      thisMonth      the entries dated this month (id, number)
      bank           the first bank account, or null; bankBalance its balance today
      check          LedgerCheckRecord::last(), or null
      byContact      App\Ledger\Reports\ByContactReport today
      latest         the three entries posted last; totals their debits by id
      backupReminder for the owner, while backups need something
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $changedOn = $lastChange === null ? null : Clock::local($lastChange->changed_at)->format('Y-m-d');
    $checkedOn = $check === null ? null : Clock::local($check['at'])->format('Y-m-d');
@endphp

@section('title', 'Home')
@section('heading', 'Home')

@section('actions')
    @can('post-entries')
        <a class="button primary" href="{{ route('journal.create') }}">New journal entry</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">Where the books stand on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @error('backup')
            <div class="notice danger" role="alert"><strong>That did not work</strong> {{ $message }}</div>
        @enderror
        @include('anvil-platform::partials.backup-reminder', ['reminder' => $backupReminder])

        <div class="stat-strip" role="list">
            <div role="listitem"><p>{{ Icon::svg('lock', 'stat-icon') }}Closed through</p>
                @if ($closedThrough === null)
                    <strong class="word">Nothing closed yet</strong><span class="stat-note">You close the books at a month end</span>
                @else
                    <strong class="word"><time datetime="{{ $closedThrough }}">{{ Figures::words($closedThrough) }}</time></strong><span class="stat-note">@if ($yearClosed !== null)Year {{ $yearClosed }} closed @else Since @endif<time datetime="{{ $changedOn }}">{{ Figures::short((string) $changedOn) }}</time></span>
                @endif
            </div>
            <div role="listitem"><p>{{ Icon::svg('journal', 'stat-icon') }}Entries dated {{ Dates::parse($today)->format('F Y') }}</p><strong>{{ $thisMonth->count() }}</strong><span class="stat-note">
                @if ($thisMonth->isEmpty()) None yet this month
                @elseif ($thisMonth->count() <= 3)@foreach ($thisMonth as $entry)<a class="entry-no" href="{{ route('journal.entry', $entry->id) }}">{{ $entry->number }}</a>{{ $loop->remaining > 1 ? ', ' : ($loop->remaining === 1 ? ' and ' : '') }}@endforeach
                @else<a class="entry-no" href="{{ route('journal.entry', $thisMonth->first()->id) }}">{{ $thisMonth->first()->number }}</a> to <a class="entry-no" href="{{ route('journal.entry', $thisMonth->last()->id) }}">{{ $thisMonth->last()->number }}</a>@endif
            </span></div>
            @if ($bank !== null)
                <div role="listitem"><p>{{ Icon::svg('accounts', 'stat-icon') }}{{ $bank->name }}</p><strong>{{ Figures::money($bankBalance) }}</strong><span class="stat-note">{{ $bank->code }} {{ $bank->name }}</span></div>
            @endif
            <div role="listitem"><p>{{ Icon::svg('check', 'stat-icon') }}Ledger check</p>
                @if ($check === null)
                    <strong class="word">Never run here</strong><span class="stat-note"><a href="{{ route('about.show') }}#ledger-check">Settings › About</a></span>
                @else
                    <strong class="word">{{ $check['passed'] ? 'Passed' : 'Found a problem' }}</strong><span class="stat-note"><time datetime="{{ $checkedOn }}">{{ Figures::short((string) $checkedOn) }}</time>, {{ Figures::count($check['entries'], 'entry', 'entries') }}</span>
                @endif
            </div>
        </div>

        <div class="grid-2">
            @foreach (['owed-to-you' => ['Receivables', 'Owed to you', $byContact->receivables, 'No one owes the business anything today.'], 'you-owe' => ['Payables', 'You owe', $byContact->payables, 'The business owes no one today.']] as $id => [$eyebrow, $heading, $part, $none])
                <section class="panel" aria-labelledby="{{ $id }}">
                    <div class="panel-heading"><div><p class="eyebrow">{{ $eyebrow }}</p><h2 id="{{ $id }}">{{ $heading }}</h2></div></div>
                    @if ($part['rows'] === [])
                        <p>{{ $none }}</p>
                    @else
                        <dl class="figure-rows">
                            @foreach ($part['rows'] as $row)<div><dt>{{ $row['contact'] }}</dt><dd>{{ Figures::money($row['amount']) }}</dd></div>@endforeach
                            <div class="total-fig"><dt>{{ $part['account'] === null ? 'Total' : 'Total, '.$part['account']->code.' '.$part['account']->name }}</dt><dd>{{ Figures::money($part['total']) }}</dd></div>
                        </dl>
                    @endif
                    <p class="card-foot"><a href="{{ route('reports.by-contact') }}">Receivables and payables by contact</a></p>
                </section>
            @endforeach
        </div>

        <section class="panel" aria-labelledby="latest">
            <div class="panel-heading"><div><p class="eyebrow">Journal</p><h2 id="latest">Latest entries</h2></div><a class="button secondary small" href="{{ route('journal') }}">The journal</a></div>
            <table class="amount-table rtable">
                <caption class="visually-hidden">The entries posted last</caption>
                <thead><tr><th scope="col">Number</th><th scope="col">Date</th><th scope="col">Memo</th><th scope="col" class="num">Amount</th></tr></thead>
                <tbody>
                    @foreach ($latest as $entry)
                        @php($date = Dates::plain($entry->entry_date))
                        <tr><td class="lead"><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a></td><td data-label="Date"><time datetime="{{ $date }}">{{ Figures::short($date) }}</time></td><td data-label="Memo" class="full">{{ $entry->memo }}</td><td class="num" data-label="Amount">{{ $totals[$entry->id]->plain() }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="card-foot muted small">In the order they were posted, the newest first.</p>
        </section>
    </div>
@endsection
