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
      sales          App\Invoicing\SalesHome::on(today) once invoicing is in use, or null
      issued         whether any invoice has been issued (carried-in ones aside)
      bankPanel, waitingLong  for bank.partials.home
      moneyOut       App\Expenses\MoneyOut::on(today) once an expense is recorded, or null
      card           the business's one card account and what it is owed, or null when it has none or several
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Support\BooksIcons')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Ledger\Dates')

@php
    $changedOn = $lastChange === null ? null : Clock::local($lastChange->changed_at)->format('Y-m-d');
    // The card has the fourth tile, in place of the ledger check; a problem the check found is still shown.
    $showCheck = $card === null || ($check !== null && ! $check['passed']);
    $checkedOn = $check === null ? null : Clock::local($check['at'])->format('Y-m-d');
@endphp

@section('title', 'Home')
@section('heading', 'Home')

@section('actions')
    @can('record-expenses')
        <a class="button primary" href="{{ route('expenses.create') }}">New expense</a>
    @endcan
    @if ($sales !== null)
        @can('manage-sales')
            <a class="button secondary" href="{{ route('sales.drafts.create') }}">New invoice</a>
            <a class="button secondary" href="{{ route('sales.payments.create') }}">Record a payment</a>
        @endcan
    @endif
    @can('post-entries')
        <a class="button secondary" href="{{ route('journal.create') }}">New journal entry</a>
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

        @if ($sales !== null)
            <p class="lock-line"><span>Owed to you <strong>{{ Figures::money(Money::ofMinor($sales['owed_minor'])) }}</strong> · Overdue <strong>{{ Figures::money(Money::ofMinor($sales['overdue_minor'])) }}</strong> · Credits <strong>{{ Figures::money(Money::ofMinor($sales['credits_minor'])) }}</strong></span></p>
        @endif

        @if ($moneyOut !== null)
            <p class="lock-line"><span>Money out this month <strong>{{ Figures::money($moneyOut['this_month']['total']) }}</strong> · last month <strong>{{ Figures::money($moneyOut['last_month']['total']) }}</strong>@foreach ($moneyOut['cards'] as $owedOn) · {{ ExpenseWords::account($owedOn['account']) }} owed <strong>{{ Figures::money($owedOn['owed']) }}</strong>@endforeach</span></p>
        @endif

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
            @if ($card !== null)
                <div role="listitem"><p>{{ BooksIcons::svg('expenses', 'stat-icon') }}{{ $card['account']->name }}</p><strong>{{ Figures::money($card['owed']) }}</strong><span class="stat-note">{{ $card['owed']->isNegative() ? 'The card owes you, on' : 'Owed on' }} <a href="{{ route('accounts.card', $card['account']) }}">{{ ExpenseWords::account($card['account']) }}</a>.@if ($card['owed']->isPositive() && ! $card['account']->isRetired())@can('record-expenses') <a href="{{ route('expenses.transfers.create', ['card' => $card['account']->id]) }}">Pay this card</a>@endcan @endif</span></div>
            @endif
            @if ($showCheck)
            <div role="listitem"><p>{{ Icon::svg('check', 'stat-icon') }}Ledger check</p>
                @if ($check === null)
                    <strong class="word">Never run here</strong><span class="stat-note"><a href="{{ route('about.show') }}#ledger-check">Settings › About</a></span>
                @else
                    <strong class="word">{{ $check['passed'] ? 'Passed' : 'Found a problem' }}</strong><span class="stat-note"><time datetime="{{ $checkedOn }}">{{ Figures::short((string) $checkedOn) }}</time>, {{ Figures::count($check['entries'], 'entry', 'entries') }}</span>
                @endif
            </div>
            @endif
        </div>

        @include('bank.partials.home')

        @if ($sales !== null && ! $issued)
            <section class="panel empty-state" aria-label="No invoices yet">
                {{ BooksIcons::svg('sales') }}
                <p><strong>No invoices yet</strong></p>
                <p>Write your first invoice: choose the customer, add lines from your items or type them, and issue it. It takes its number and goes into the books only when you issue it.</p>
                @can('manage-sales')
                    <div class="cluster"><a class="button primary" href="{{ route('sales.drafts.create') }}">New invoice</a><a class="button secondary" href="{{ route('sales.items') }}">Items</a></div>
                @endcan
            </section>
        @endif

        @if ($sales !== null && ($issued || $sales['most_overdue'] !== []))
            <section class="panel" aria-labelledby="home-overdue">
                <div class="panel-heading"><div><p class="eyebrow">Receivables</p><h2 id="home-overdue">Most overdue</h2></div><a class="button secondary small" href="{{ route('sales') }}">Invoices</a></div>
                @if ($sales['most_overdue'] === [])
                    <p>Nothing is overdue on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">The invoices most overdue on {{ Figures::words($today) }}, the longest overdue first</caption>
                        <thead><tr><th scope="col">Invoice</th><th scope="col">Customer</th><th scope="col">Due</th><th scope="col" class="num">Days past due</th><th scope="col" class="num">Open</th></tr></thead>
                        <tbody>
                            @foreach ($sales['most_overdue'] as $invoice)
                                <tr>
                                    <td class="lead"><a class="entry-no" href="{{ route('sales.invoice', $invoice['invoice_id']) }}">{{ $invoice['number'] }}</a>@if ($invoice['carried_in']) <span class="chip">Carried in</span>@endif</td>
                                    <td data-label="Customer"><a href="{{ route('sales.customer', $invoice['contact_id']) }}">{{ $invoice['customer'] }}</a></td>
                                    <td data-label="Due"><time datetime="{{ $invoice['due_date'] }}">{{ Figures::short($invoice['due_date']) }}</time></td>
                                    <td class="num" data-label="Days past due">{{ $invoice['days_past_due'] }}</td>
                                    <td class="num" data-label="Open">{{ Money::ofMinor($invoice['open_minor'])->plain() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
                <p class="card-foot muted small">Up to five, the longest overdue first. An invoice is <span class="term">overdue</span> from the day after its due date.@if (! $issued) A <span class="term">carried-in</span> invoice is one from before you started invoicing here, entered so it can be paid and aged. It posts nothing: your opening balances already hold it.@endif <a href="{{ route('sales.receivables') }}">Receivables and aging</a></p>
            </section>
        @endif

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

        @if ($moneyOut !== null)
            <p class="sign-rule"><span class="term">Money out</span> is what the expenses list totals for the month: expenses and tax payments, less refunds, voids left out, by each document's date. Transfers and journal entries are not money out. A missing receipt is found with the list's "No receipt" filter.</p>
        @endif
    </div>
@endsection
