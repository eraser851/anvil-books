@extends('anvil-ui::layouts.app')

{{--
    A vendor's page (VendorsController@show; mockups/books-0.8, BM179).
      vendor    App\Models\Contact
      today     the date its figures are read on; year, that date's
      page      App\Expenses\VendorReading::page()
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

@php($default = $page['default_account'])

@section('title', $vendor->name)
@section('eyebrow', 'Vendor')
@section('heading', $vendor->name)
@section('actions')
    @if ($vendor->retired_at !== null)<div class="chips"><span class="chip off">Retired</span></div>@endif
    @can('record-expenses')
        @if ($vendor->retired_at === null)<a class="button primary" href="{{ route('expenses.create', ['vendor' => $vendor->id]) }}">New expense</a>@endif
        <a class="button secondary" href="{{ route('expenses.refunds.create', ['vendor' => $vendor->id]) }}">Record a refund</a>
    @endcan
@endsection

@section('content')
    <div class="stack-lg">
        <div class="stat-strip" role="list">
            <div role="listitem"><p>{{ BooksIcons::svg('expenses', 'stat-icon') }}Paid in {{ $year }}</p><strong>{{ Figures::money($page['paid_this_year']) }}</strong><span class="stat-note">On <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></span></div>
            <div role="listitem"><p>{{ BooksIcons::svg('expenses', 'stat-icon') }}Paid in {{ $year - 1 }}</p><strong>{{ Figures::money($page['paid_last_year']) }}</strong><span class="stat-note">Documents only</span></div>
            <div role="listitem"><p>{{ Icon::svg('accounts', 'stat-icon') }}Payables owed</p><strong>{{ Figures::money($page['payables']) }}</strong><span class="stat-note">On <time datetime="{{ $today }}">{{ Figures::short($today) }}</time>, from the ledger</span></div>
            <div role="listitem"><p>{{ Icon::svg('journal', 'stat-icon') }}Default account</p><strong class="word">{{ $default === null ? 'None' : ExpenseWords::account($default) }}</strong><span class="stat-note">@if ($default?->isRetired())Retired: a new expense starts with none. @endif<a href="{{ route('contacts.show', $vendor) }}">{{ $vendor->is_vendor && (auth()->user()?->can('manage-contacts') ?? false) ? 'Change' : 'The contact' }}</a></span></div>
        </div>

        @include('books.partials.problems', ['title' => 'The documents can\'t be shown for those dates.'])
        <form class="report-controls panel-inset" method="get" action="{{ route('expenses.vendors.show', $vendor) }}" aria-label="Which dates" novalidate>
            <div class="field"><label for="vd-from">From</label><input type="date" id="vd-from" name="from" value="{{ $from }}" {!! $problems->attributes('vd-from') !!}>@include('books.partials.field-error', ['id' => 'vd-from'])</div>
            <div class="field"><label for="vd-to">To</label><input type="date" id="vd-to" name="to" value="{{ $to }}" {!! $problems->attributes('vd-to') !!}>@include('books.partials.field-error', ['id' => 'vd-to'])</div>
            <button type="submit" class="button secondary">Show</button>
        </form>

        @if ($read)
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
                    <p class="sign-rule">From the documents' lines, a refund's lines as a minus, voids left out. An account that comes to zero is left out.</p>
                @endif
            </section>
            <section class="panel" aria-labelledby="vd-docs">
                <div class="panel-heading"><div><p class="eyebrow">Its documents, voids shown</p><h2 id="vd-docs">Expenses and refunds</h2></div></div>
                @if ($page['documents'] === [])
                    <p>No document names {{ $vendor->name }} in these dates.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">The documents of {{ $vendor->name }}, oldest first</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Document</th><th scope="col">Paid from or into</th><th scope="col">Account</th><th scope="col">Receipt</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($page['documents'] as $row)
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
