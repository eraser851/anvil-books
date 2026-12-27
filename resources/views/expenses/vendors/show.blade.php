@extends('anvil-ui::layouts.app')

{{--
    A vendor's page (VendorsController@show; mockups/books-0.8, BM179; once bills have a start date
    mockups/books-0.11, BM305: what is owed first, then its bills and their payments and credits).
      vendor    App\Models\Contact
      today     the date its figures are read on; year, that date's
      page      App\Expenses\VendorReading::page(), or with bills App\Bills\VendorPage::on()
      withBills whether bills have a start date
      read      whether the dates asked for could be read
      from, to  the dates shown (as typed, when they can't be read)
      problems  App\Http\Books\Problems: the dates
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Models\Expense')
@use('App\Support\BooksIcons')

@php
    $default = $page['default_account'];
    $documents = $withBills ? $page['expenses'] : $page['documents'];
@endphp

@section('title', $vendor->name)
@section('eyebrow', 'Vendor')
@section('heading', $vendor->name)
@section('actions')
    @if ($vendor->retired_at !== null)<div class="chips"><span class="chip off">Retired</span></div>@endif
    @can('record-expenses')
        @if ($withBills)
            @if ($vendor->retired_at === null)<a class="button primary" href="{{ route('expenses.bills.create', ['vendor' => $vendor->id]) }}">New bill</a>@endif
            <a class="button secondary" href="{{ route('expenses.bills.payments.create', ['vendor' => $vendor->id]) }}">Record a payment</a>
            <a class="button secondary" href="{{ route('expenses.bills.credits.create', ['vendor' => $vendor->id]) }}">Record a vendor credit</a>
        @endif
        @if ($vendor->retired_at === null)<a class="button {{ $withBills ? 'secondary' : 'primary' }}" href="{{ route('expenses.create', ['vendor' => $vendor->id]) }}">New expense</a>@endif
        <a class="button secondary" href="{{ route('expenses.refunds.create', ['vendor' => $vendor->id]) }}">Record a refund</a>
    @endcan
@endsection

@section('content')
    <div class="stack-lg">
        <div class="stat-strip" role="list">
            @if ($withBills)
                @php($open = count($page['open_bills']))
                <div role="listitem"><p>{{ Icon::svg('accounts', 'stat-icon') }}You owe</p><strong>{{ Settling::words($page['total_minor']) }}</strong><span class="stat-note">{{ $open === 0 ? 'No open bill' : Figures::count($open, 'open bill', 'open bills') }}, on <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></span>
                    @if ($page['overdue_count'] > 0)<span class="stat-note">{{ Settling::words($page['overdue_minor']) }} overdue</span>@endif
                    @if ($page['held_minor'] !== 0)<span class="stat-note">After {{ Settling::words($page['held_minor']) }} of credit</span>@endif
                    @if ($page['payables']->minor() !== $page['total_minor'])<span class="stat-note"><a href="{{ route('expenses.owed') }}">Payables hold {{ Figures::money($page['payables']) }}</a></span>@endif
                </div>
            @endif
            <div role="listitem"><p>{{ BooksIcons::svg('expenses', 'stat-icon') }}Paid in {{ $year }}</p><strong>{{ Figures::money($page['paid_this_year']) }}</strong><span class="stat-note">{{ $withBills ? 'Bills and expenses, on' : 'On' }} <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></span></div>
            <div role="listitem"><p>{{ BooksIcons::svg('expenses', 'stat-icon') }}Paid in {{ $year - 1 }}</p><strong>{{ Figures::money($page['paid_last_year']) }}</strong><span class="stat-note">Documents only</span></div>
            @if (! $withBills)<div role="listitem"><p>{{ Icon::svg('accounts', 'stat-icon') }}Payables owed</p><strong>{{ Figures::money($page['payables']) }}</strong><span class="stat-note">On <time datetime="{{ $today }}">{{ Figures::short($today) }}</time>, from the ledger</span></div>@endif
            <div role="listitem"><p>{{ Icon::svg('journal', 'stat-icon') }}Default account</p><strong class="word">{{ $default === null ? 'None' : ExpenseWords::account($default) }}</strong><span class="stat-note">@if ($default?->isRetired())Retired: a new {{ $withBills ? 'bill or expense' : 'expense' }} starts with none. @endif<a href="{{ route('contacts.show', $vendor) }}">{{ $vendor->is_vendor && (auth()->user()?->can('manage-contacts') ?? false) ? 'Change' : 'The contact' }}</a></span></div>
        </div>

        @include('books.partials.problems', ['title' => 'The documents can\'t be shown for those dates.'])
        <form class="report-controls panel-inset" method="get" action="{{ route('expenses.vendors.show', $vendor) }}" aria-label="Which dates" novalidate>
            <div class="field"><label for="vd-from">From</label><input type="date" id="vd-from" name="from" value="{{ $from }}" {!! $problems->attributes('vd-from') !!}>@include('books.partials.field-error', ['id' => 'vd-from'])</div>
            <div class="field"><label for="vd-to">To</label><input type="date" id="vd-to" name="to" value="{{ $to }}" {!! $problems->attributes('vd-to') !!}>@include('books.partials.field-error', ['id' => 'vd-to'])</div>
            <button type="submit" class="button secondary">Show</button>
        </form>

        @if ($read)
            @includeWhen($withBills, 'expenses.vendors.bills')
            <section class="panel" aria-labelledby="vd-accts">
                <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $from }}">{{ Figures::words($from) }}</time> to <time datetime="{{ $to }}">{{ Figures::words($to) }}</time></p><h2 id="vd-accts">Totals by account</h2></div></div>
                @if ($page['by_account'] === [])
                    <p>Nothing in these dates counts: no document, or only ones that are void or come to zero.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">What the documents of {{ $vendor->name }} put on each account</caption>
                        <thead><tr><th scope="col">Account</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($page['by_account'] as $row)
                                @php($kind = ExpenseWords::documentLineKind(Expense::KIND_SALES_TAX_PAYMENT, $row['account']))
                                <tr><td class="lead"><span class="code">{{ $row['account']->code }}</span> {{ $row['account']->name }}@if ($kind !== null)@include('expenses.partials.line-kind', ['words' => $kind])@endif</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($row['amount']->minor()) }}</td></tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><td class="full">Total</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($page['total']->minor()) }}</td></tr></tfoot>
                    </table>
                    @if ($withBills)
                        <p class="sign-rule">From the lines of bills and expenses, a credit's and a refund's lines as a minus, voids left out. A payment of bills is not counted again here. So this is what was bought in these dates, paid or not: a bill still owed makes it more than what was paid. An account that comes to zero is left out.</p>
                    @else
                        <p class="sign-rule">From the documents' lines, a refund's lines as a minus, voids left out. An account that comes to zero is left out.</p>
                    @endif
                @endif
            </section>
            <section class="panel" aria-labelledby="vd-docs">
                <div class="panel-heading"><div><p class="eyebrow">{{ $withBills ? 'Voids shown' : 'Its documents, voids shown' }}</p><h2 id="vd-docs">Expenses and refunds</h2></div></div>
                @if ($documents === [])
                    <p>No {{ $withBills ? 'expense or refund' : 'document' }} names {{ $vendor->name }} in these dates.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">The {{ $withBills ? 'expenses and refunds' : 'documents' }} of {{ $vendor->name }}, oldest first</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Document</th><th scope="col">Paid from or into</th><th scope="col">Account</th><th scope="col">Receipt</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($documents as $row)
                                @include('expenses.partials.document-row', ['row' => $row, 'names' => false])
                            @endforeach
                        </tbody>
                    </table>
                @endif
                <p class="sign-rule">A refund is a minus: money the vendor paid back. A void document keeps its number; its row is struck through and counts nothing.</p>
            </section>
        @endif
    </div>
@endsection
