@extends('anvil-ui::layouts.app')

{{--
    Expenses › What you owe (WhatYouOweController; mockups/books-0.11: BM303 what-you-owe,
    BM304 what-you-owe-credit, and BM317 on a phone).
      report     App\Bills\WhatYouOweReport on the date, or null when the date can't be read
      date       the date shown (as typed, when it can't be read)
      problems   App\Http\Books\Problems: the date that can't be read
      bills      this page's share of the open bills, the earliest due first; page, pages, perPage the paging
      startDate  the start date for bills, or null
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    // A minus is written in brackets here, as Receivables writes it.
    $total = static fn (int $minor): string => $minor < 0 ? '('.Money::ofMinor(abs($minor))->plain().')' : Money::ofMinor($minor)->plain();
    $cell = static fn (int $minor): string => $minor === 0 ? '' : $total($minor);
    $accountName = $report?->account === null ? 'the payables account' : $report->account->code.' '.$report->account->name;
@endphp

@section('title', 'What you owe')
@section('heading', 'Expenses')
@can('record-expenses')
    @if ($startDate !== null)
        @section('actions')
            <a class="button primary" href="{{ route('expenses.bills.payments.run') }}">Record bill payments</a>
        @endsection
    @endif
@endcan

@section('content')
    <p class="page-lead">What vendors are owed on their bills, grouped by how far past its due date each bill is on the date you choose.</p>
    @include('expenses.partials.tabs', ['current' => 'expenses.owed'])
    <div class="stack-lg">
        @include('expenses.bills.start-note')
        @include('books.partials.problems', ['title' => 'What you owe can\'t be shown for that date.'])

        @if ($startDate === null)
            <section class="panel empty-state" aria-label="No bills yet">
                {{ \App\Support\BooksIcons::svg('expenses') }}
                <p><strong>No bills yet</strong></p>
                <p>What you owe is added up from the bills vendors send you. When bills are kept here, each open one is listed by vendor and by age.@if ($report !== null && $report->payablesMinor !== 0) Until then the ledger alone says it: {{ $accountName }} holds {{ Settling::words($report->payablesMinor) }} on <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>.@endif</p>
                <div class="cluster">@can('record-expenses')<a class="button primary" href="{{ route('bills-settings.edit') }}">Set the start date</a>@endcan<a class="button secondary" href="{{ route('expenses.vendors') }}">Vendors</a></div>
            </section>
        @else
            @if ($report !== null)
                <p class="lock-line money-line"><span>On <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>: you owe <strong>{{ Settling::words($report->owedMinor()) }}</strong></span> <span>Overdue <strong>{{ Settling::words($report->overdueMinor) }}</strong></span> <span>Credits <strong>{{ Settling::words($report->creditsMinor()) }}</strong></span></p>
            @endif

            <form class="report-controls panel-inset" method="get" action="{{ route('expenses.owed') }}" aria-label="Which date" novalidate>
                <div class="field"><label for="wo-date">As of</label><input type="date" id="wo-date" name="date" value="{{ $date }}" {!! $problems->attributes('wo-date') !!}>@include('books.partials.field-error', ['id' => 'wo-date'])</div>
                <button type="submit" class="button secondary">Show</button>
                @if ($report !== null)
                    <a class="button secondary push" href="{{ route('expenses.owed', ['date' => $date, 'format' => 'csv']) }}">Download CSV</a>
                @endif
            </form>

            @if ($report !== null && $report->isEmpty())
                <section class="panel empty-state" aria-label="You owe no vendor anything">
                    {{ \Anvil\Ui\Icon::svg('check') }}
                    <p><strong>You owe no vendor anything</strong></p>
                    <p>No bill is open and no vendor holds credit of yours on <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>. When you record a bill, what is owed on it is listed here by vendor and by age.</p>
                    @can('record-expenses')
                        <div class="cluster"><a class="button primary" href="{{ route('expenses.bills.create') }}">New bill</a></div>
                    @endcan
                </section>
            @elseif ($report !== null)
                <section class="panel" aria-labelledby="wo-aging">
                    <div class="panel-heading"><div><p class="eyebrow">On <time datetime="{{ $date }}">{{ Figures::words($date) }}</time></p><h2 id="wo-aging">What you owe, by vendor</h2></div></div>
                    <div class="table-wrap">
                        <table class="amount-table rtable aging">
                            <caption class="visually-hidden">What is owed by vendor and days past due on {{ Figures::words($date) }}</caption>
                            <thead><tr><th scope="col">Vendor</th>@foreach ($report->buckets as $bucket)<th scope="col" class="num">{{ $bucket['label'] }}</th>@endforeach<th scope="col" class="num">Credit</th><th scope="col" class="num">Total</th></tr></thead>
                            <tbody>
                                @foreach ($report->vendors as $row)
                                    <tr>
                                        <td class="lead">@if ($row['contact_id'] !== null)<a href="{{ route('expenses.vendors.show', $row['contact_id']) }}">{{ $row['vendor'] }}</a>@else{{ $row['vendor'] }}@endif</td>
                                        @foreach ($report->buckets as $bucket)
                                            <td class="num" data-label="{{ $bucket['label'] }}">{{ $cell($row['buckets'][$bucket['key']]) }}</td>
                                        @endforeach
                                        <td class="num" data-label="Credit">{{ $cell($row['credit_minor']) }}</td>
                                        <td class="num main-amount" data-label="Total">{{ $total($row['total_minor']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><td class="full">Totals</td>@foreach ($report->buckets as $bucket)<td class="num" data-label="{{ $bucket['label'] }}">{{ $total($report->totals['buckets'][$bucket['key']]) }}</td>@endforeach<td class="num" data-label="Credit">{{ $total($report->totals['credit_minor']) }}</td><td class="num main-amount" data-label="Total">{{ $total($report->totals['total_minor']) }}</td></tr></tfoot>
                        </table>
                    </div>
                    @if ($report->matchesTheLedger())
                        <p class="lock-line">{{ \Anvil\Ui\Icon::svg('check') }}<span>The total, <strong>{{ Settling::words($report->owedMinor()) }}</strong>, equals {{ $accountName }} on <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>.</span></p>
                    @else
                        @include('expenses.owed.differs')
                    @endif
                    <p class="sign-rule">Days past due are counted from the due date; due today is not due yet. What a vendor holds of yours is its own column, in brackets, so the total should equal {{ $accountName }}.</p>
                </section>

                <section class="panel" aria-labelledby="wo-open">
                    <div class="panel-heading"><div><p class="eyebrow">On <time datetime="{{ $date }}">{{ Figures::words($date) }}</time></p><h2 id="wo-open">Open bills</h2></div></div>
                    @if ($report->bills === [])
                        <p>No bill is open on this date.</p>
                    @else
                        <table class="amount-table rtable">
                            <caption class="visually-hidden">Each open bill and its age on {{ Figures::words($date) }}, the earliest due first</caption>
                            <thead><tr><th scope="col">Bill</th><th scope="col">Vendor</th><th scope="col">Due</th><th scope="col" class="num">Days past due</th><th scope="col" class="num">Owed</th></tr></thead>
                            <tbody>
                                @php($names = array_column($report->vendors, 'vendor', 'contact_id'))
                                @foreach ($bills as $bill)
                                    <tr>
                                        <td class="lead"><a class="entry-no" href="{{ route('expenses.bills.show', $bill['bill_id']) }}">{{ $bill['label'] }}</a>@if ($bill['number'] !== null) <span class="doc-ref">{{ $bill['number'] }}</span>@endif @if ($bill['carried_in']) <span class="chip">Carried in</span>@endif</td>
                                        <td data-label="Vendor"><a href="{{ route('expenses.vendors.show', $bill['contact_id']) }}">{{ $names[$bill['contact_id']] }}</a></td>
                                        <td data-label="Due"><time datetime="{{ $bill['due_date'] }}">{{ Figures::short($bill['due_date']) }}</time></td>
                                        <td class="num" data-label="Days past due">{{ $bill['days_late'] }}</td>
                                        <td class="num main-amount" data-label="Owed">{{ $total($bill['owed_minor']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><td class="full">Total</td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Owed">{{ $total(array_sum($report->totals['buckets'])) }}</td></tr></tfoot>
                        </table>
                        @if ($pages > 1)
                            @php($first = ($page - 1) * $perPage + 1)
                            <nav class="pager" aria-label="Pages of open bills">
                                <p>Open bills {{ $first }} to {{ $first + count($bills) - 1 }} of {{ count($report->bills) }}. The total is of every page.</p>
                                <div class="cluster">
                                    @if ($page > 1)
                                        <a class="button secondary small" href="{{ route('expenses.owed', ['date' => $date, 'page' => $page - 1]) }}#wo-open">Earlier due</a>
                                    @endif
                                    @if ($page < $pages)
                                        <a class="button secondary small" href="{{ route('expenses.owed', ['date' => $date, 'page' => $page + 1]) }}#wo-open">Later due</a>
                                    @endif
                                </div>
                            </nav>
                        @endif
                    @endif
                    <p class="sign-rule">A bill is <span class="term">overdue</span> from the day after its due date. The CSV holds the figures by vendor.</p>
                </section>
            @endif
        @endif
    </div>
@endsection
