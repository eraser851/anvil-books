@extends('anvil-ui::layouts.app')

{{--
    Home once entries are posted (HomeController): what waits to be done, then the figures, then the lists.
      today          today's date
      toDo           App\Http\Books\ToDo::lines(): what waits, each line with its one link
      closedThrough  the lock date, or null
      lastChange     the newest App\Models\LockChange, or null
      yearClosed     the year the lock date closed, when its last change was that year's close
      bank           the first bank account, or null; bankBalance its balance today
      check          LedgerCheckRecord::last(), or null; showCheck whether a passed or missing one is said
      byContact      App\Ledger\Reports\ByContactReport today
      latest         the three entries posted last; totals their debits by id
      reset          when and how a forgotten password was reset (Anvil\Platform\Password\ResetNotice), once, or null
      backupReminder for the owner, while backups need something
      sales          App\Invoicing\SalesHome::on(today) once invoicing is in use, or null
      issued         whether any invoice has been issued (carried-in ones aside)
      bills          App\Bills\BillsHome::on(today) once bills have a start date, or null
      bankPanel      for bank.partials.home
      moneyOut       App\Expenses\MoneyOut::on(today) once an expense or a payment of bills is recorded, or null
      cards          every card account and what it is owed (MoneyOut's)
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
    $owedToYou = $sales === null ? $byContact->receivables['total'] : Money::ofMinor($sales['owed_minor']);
    $checkedOn = $check === null ? null : Clock::local($check['at'])->format('Y-m-d');
@endphp

@section('title', 'Home')
@section('heading', 'Home')

@section('actions')
    @can('record-expenses')
        <a class="button primary" href="{{ route('expenses.create') }}">New expense</a>
        @if ($bills !== null)<a class="button secondary" href="{{ route('expenses.bills.create') }}">New bill</a>@endif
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
        {{-- Once, at the first visit after a forgotten password was reset. --}}
        @include('anvil-platform::partials.password-reset-notice', ['reset' => $reset])
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @error('backup')
            <div class="notice danger" role="alert"><strong>That did not work</strong> {{ $message }}</div>
        @enderror
        @include('anvil-platform::partials.backup-reminder', ['reminder' => $backupReminder])

        @if ($toDo === [])
            <section aria-labelledby="home-todo">
                <h2 class="visually-hidden" id="home-todo">To do</h2>
                <p class="lock-line">{{ Icon::svg('check') }}<span>{{ $backupReminder === null ? 'Nothing needs doing now.' : 'Nothing else needs doing now.' }}</span></p>
            </section>
        @else
            <section class="panel" aria-labelledby="home-todo">
                <div class="panel-heading"><div><h2 id="home-todo">To do</h2></div></div>
                <ul class="todo-list" role="list">
                    @foreach ($toDo as $line)
                        <li><span class="todo-text"><strong>{{ $line['what'] }}</strong>@if ($line['more'] !== null) <span>{{ $line['more'] }}</span>@endif</span> <a class="button secondary small" href="{{ $line['href'] }}">{{ $line['link'] }}<span class="visually-hidden">{{ $line['about'] }}</span></a></li>
                    @endforeach
                </ul>
            </section>
        @endif

        <div class="stat-strip home-figures" role="list">
            @if ($bank !== null)
                <div role="listitem"><p>{{ BooksIcons::svg('bank', 'stat-icon') }}{{ $bank->name }}</p><strong>{{ Figures::money($bankBalance) }}</strong><span class="stat-note">Account {{ $bank->code }}</span></div>
            @endif
            <div role="listitem"><p>{{ BooksIcons::svg('sales', 'stat-icon') }}Owed to you</p><strong>{{ Figures::money($owedToYou) }}</strong>
                @if ($sales !== null)
                    <span class="stat-note">{{ $sales['overdue_count'] === 0 ? 'Nothing overdue' : Figures::money(Money::ofMinor($sales['overdue_minor'])).' overdue' }}</span>
                    @if ($sales['credits_minor'] !== 0)<span class="stat-note">After {{ Figures::money(Money::ofMinor($sales['credits_minor'])) }} of credits</span>@endif
                @endif
                <span class="stat-note no-print"><a href="{{ $sales === null ? route('reports.by-contact').'#bc-rec' : route('sales.receivables') }}">Who owes you</a></span>
            </div>
            <div role="listitem"><p>{{ Icon::svg('contacts', 'stat-icon') }}You owe</p><strong>{{ Figures::money($bills === null ? $byContact->payables['total'] : Money::ofMinor($bills['owed_minor'])) }}</strong>
                @if ($bills === null)
                    <span class="stat-note no-print"><a href="{{ route('expenses.vendors') }}">What each vendor is owed</a></span>
                @else
                    <span class="stat-note">{{ $bills['overdue_count'] === 0 ? 'Nothing overdue' : Figures::money(Money::ofMinor($bills['overdue_minor'])).' overdue' }}</span>
                    @if ($bills['credits_minor'] !== 0)<span class="stat-note">After {{ Figures::money(Money::ofMinor($bills['credits_minor'])) }} of credits</span>@endif
                    @if ($bills['difference_minor'] !== 0)<span class="stat-note">Payables hold {{ Figures::money(Money::ofMinor($bills['payables_minor'])) }}</span>@endif
                    <span class="stat-note no-print"><a href="{{ route('expenses.owed') }}">What you owe</a></span>
                @endif
            </div>
            @if ($moneyOut !== null)
                <div role="listitem"><p>{{ BooksIcons::svg('expenses', 'stat-icon') }}Money out this month</p><strong>{{ Figures::money($moneyOut['this_month']['total']) }}</strong><span class="stat-note">Last month {{ Figures::money($moneyOut['last_month']['total']) }}</span></div>
            @endif
        </div>

        <p class="lock-line">{{ Icon::svg('lock') }}<span class="money-line">
            @if ($closedThrough === null)
                <span>Nothing closed yet. You close the books at a month end.</span>
            @else
                <span>Closed through <strong><time datetime="{{ $closedThrough }}">{{ Figures::words($closedThrough) }}</time></strong>, @if ($yearClosed !== null)year {{ $yearClosed }} closed on @else since @endif<time datetime="{{ $changedOn }}">{{ Figures::short((string) $changedOn) }}</time></span>
            @endif
            @foreach ($cards as $card)
                @if (! $card['owed']->isPositive())
                    <span>@if ($card['owed']->isZero())Nothing owed on @else{{ Figures::money($card['owed']->negated()) }} owed to you on @endif<a href="{{ route('accounts.card', $card['account']) }}">{{ ExpenseWords::account($card['account']) }}</a></span>
                @endif
            @endforeach
            @if ($showCheck && $check === null)
                <span>Ledger check never run here: <a href="{{ route('about.show') }}#ledger-check">Settings › About</a></span>
            @elseif ($showCheck && $check['passed'])
                <span>Ledger check passed <time datetime="{{ $checkedOn }}">{{ Figures::short((string) $checkedOn) }}</time>, {{ Figures::count($check['entries'], 'entry', 'entries') }}</span>
            @endif
        </span></p>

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

        @if ($sales !== null && $sales['most_overdue'] !== [])
            <section class="panel" aria-labelledby="home-overdue">
                <div class="panel-heading"><div><h2 id="home-overdue">Most overdue invoices</h2></div><a class="button secondary small" href="{{ route('sales') }}">Invoices</a></div>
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
                                <td class="num main-amount" data-label="Open">{{ Money::ofMinor($invoice['open_minor'])->plain() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="card-foot muted small">Up to five, the longest overdue first. An invoice is <span class="term">overdue</span> from the day after its due date.@if (! $issued) A <span class="term">carried-in</span> invoice is one from before you started invoicing here, entered so it can be paid and aged. It posts nothing: your opening balances already hold it.@endif <a href="{{ route('sales.receivables') }}">Receivables and aging</a></p>
            </section>
        @endif

        <section class="panel" aria-labelledby="latest">
            <div class="panel-heading"><div><h2 id="latest">Latest entries</h2></div><a class="button secondary small" href="{{ route('journal') }}">The journal</a></div>
            <table class="amount-table rtable">
                <caption class="visually-hidden">The entries posted last</caption>
                <thead><tr><th scope="col">Number</th><th scope="col">Date</th><th scope="col">Memo</th><th scope="col" class="num">Amount</th></tr></thead>
                <tbody>
                    @foreach ($latest as $entry)
                        @php($date = Dates::plain($entry->entry_date))
                        <tr><td class="lead"><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a></td><td data-label="Date"><time datetime="{{ $date }}">{{ Figures::short($date) }}</time></td><td data-label="Memo" class="full">{{ $entry->memo }}</td><td class="num main-amount" data-label="Amount">{{ $totals[$entry->id]->plain() }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="card-foot muted small">In the order they were posted, the newest first.</p>
        </section>

        @if ($moneyOut !== null)
            <p class="sign-rule"><span class="term">Money out</span> is what the expenses list totals for the month: @if ($bills === null)expenses and tax payments,@else{{ 'expenses, payments of bills and tax payments,' }}@endif less refunds, voids left out, by each document's date.@if ($bills !== null) A bill is not money out until it is paid.@endif Transfers and journal entries are not money out. A missing receipt is found with the list's "No receipt" filter.</p>
        @endif
    </div>
@endsection
