@extends('anvil-ui::layouts.app')

{{--
    Sales › Receivables (ReceivablesController; mockups/books-0.7: receivables,
    receivables-credit, receivables-empty).
      report        App\Invoicing\AgingReport on the date, or null when the date can't be read
      date          the date shown (as typed, when it can't be read)
      problems      App\Http\Books\Problems: the date that can't be read
      invoices      this page's share of the open invoices, the earliest due first
      invoiceCount  how many invoices are open; page, pages, perPage the paging
      account       the receivables account, or null
      startDate     the invoicing start date, or null
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')
@use('App\Models\Contact')

@php
    $cell = static fn (int $minor): string => $minor === 0 ? '' : Money::ofMinor(abs($minor))->plain();
    $total = static fn (int $minor): string => $minor < 0 ? '('.Money::ofMinor(abs($minor))->plain().')' : Money::ofMinor($minor)->plain();
    $dollars = static fn (int $minor): string => Figures::money(Money::ofMinor($minor));
    $accountName = isset($account) && $account !== null ? $account->code.' '.$account->name : 'the receivables account';
@endphp

@section('title', 'Receivables')
@section('heading', 'Sales')
@section('actions')
    @can('manage-sales')
        <a class="button primary" href="{{ route('sales.drafts.create') }}">New invoice</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead"><span class="term">Receivables</span> are what customers owe. The <span class="term">aging</span> groups each open balance by how far past its due date it is on the date you choose.</p>
    @include('invoicing.partials.tabs', ['current' => 'sales.receivables'])
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        @include('books.partials.problems', ['problems' => $problems, 'title' => 'The receivables can\'t be shown for that date.'])

        @if ($report !== null)
            <p class="lock-line money-line"><span>On <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>: owed to you <strong>{{ $dollars($report->owedMinor) }}</strong></span> <span>Overdue <strong>{{ $dollars($report->overdueMinor) }}</strong></span> <span>Credits <strong>{{ $dollars($report->creditsMinor) }}</strong></span></p>
        @endif

        <form class="report-controls panel-inset" method="get" action="{{ route('sales.receivables') }}" aria-label="Which date" novalidate>
            <div class="field"><label for="ar-date">As of</label><input type="date" id="ar-date" name="date" value="{{ $date }}" {!! $problems->attributes('ar-date') !!}>@include('books.partials.field-error', ['id' => 'ar-date'])</div>
            <button type="submit" class="button secondary">Show</button>
            @if ($report !== null)
                <a class="button secondary push" href="{{ route('sales.receivables', ['date' => $date, 'format' => 'csv']) }}">Download CSV</a>
            @endif
        </form>

        @if ($report !== null && $report->isEmpty())
            <section class="panel empty-state" aria-label="Nobody owes you anything">
                {{ \Anvil\Ui\Icon::svg('check') }}
                <p><strong>Nobody owes you anything</strong></p>
                <p>No invoice is open and no customer holds credit on <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>. When you issue an invoice, what is owed on it is listed here by customer and by age.</p>
                @can('manage-sales')
                    <div class="cluster"><a class="button primary" href="{{ route('sales.drafts.create') }}">New invoice</a></div>
                @endcan
            </section>
        @elseif ($report !== null)
            @php
                $names = array_column($report->customers, 'customer', 'contact_id');
                $missing = array_diff(array_unique(array_column($invoices, 'contact_id')), array_keys($names));
                if ($missing !== []) {
                    $names += Contact::query()->whereIn('id', $missing)->pluck('name', 'id')->all();
                }
            @endphp
            <section class="panel" aria-labelledby="ar-aging">
                <div class="panel-heading"><div><p class="eyebrow">On <time datetime="{{ $date }}">{{ Figures::words($date) }}</time></p><h2 id="ar-aging">Aging by customer</h2></div></div>
                <div class="table-wrap">
                    <table class="amount-table rtable aging">
                        <caption class="visually-hidden">Open balances by customer and days past due on {{ Figures::words($date) }}</caption>
                        <thead><tr><th scope="col">Customer</th>@foreach ($report->buckets as $bucket)<th scope="col" class="num">{{ $bucket['label'] }}</th>@endforeach<th scope="col" class="num">Credit</th><th scope="col" class="num">Total</th></tr></thead>
                        <tbody>
                            @foreach ($report->customers as $row)
                                <tr>
                                    <td class="lead">@if ($row['contact_id'] > 0)<a href="{{ route('sales.customer', $row['contact_id']) }}">{{ $row['customer'] }}</a>@else{{ $row['customer'] }}@endif</td>
                                    @foreach ($report->buckets as $bucket)
                                        <td class="num" data-label="{{ $bucket['label'] }}">{{ $cell($row['buckets'][$bucket['key']]) }}</td>
                                    @endforeach
                                    <td class="num" data-label="Credit">{{ $row['credit_minor'] === 0 ? '' : $total($row['credit_minor']) }}</td>
                                    <td class="num main-amount" data-label="Total">{{ $total($row['total_minor']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><td class="full">Totals</td>@foreach ($report->buckets as $bucket)<td class="num" data-label="{{ $bucket['label'] }}">{{ Money::ofMinor($report->totals['buckets'][$bucket['key']])->plain() }}</td>@endforeach<td class="num" data-label="Credit">{{ $total($report->totals['credit_minor']) }}</td><td class="num main-amount" data-label="Total">{{ $total($report->totals['total_minor']) }}</td></tr></tfoot>
                    </table>
                </div>
                @if ($report->matchesTheLedger())
                    <p class="lock-line">{{ \Anvil\Ui\Icon::svg('check') }}<span>The total, <strong>{{ $dollars($report->totals['total_minor']) }}</strong>, equals {{ $accountName }} on <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>.</span></p>
                @else
                    @php($apart = array_values(array_filter($report->customers, static fn (array $row): bool => $row['difference_minor'] !== 0)))
                    <div class="notice danger" role="alert"><strong>The total doesn't equal {{ $accountName }}.</strong> The aging's total is {{ $dollars($report->totals['total_minor']) }}; {{ $accountName }} holds {{ $dollars($report->receivablesMinor) }} on {{ Figures::words($date) }}, a difference of {{ $dollars(abs($report->differenceMinor)) }}.@if ($apart !== []) It is {{ implode(', ', array_map(static fn (array $row): string => $row['customer'].' ('.$total($row['difference_minor']).')', $apart)) }}.@endif Run the ledger check in Settings › About, and look at the lines on {{ $accountName }} for these customers.</div>
                @endif
                <p class="sign-rule">Days past due are counted from the due date; due today is current. A customer's credit (money paid in and not yet applied) is its own column, in brackets, so the total equals {{ $accountName }}.</p>
            </section>

            <section class="panel" aria-labelledby="ar-open">
                <div class="panel-heading"><div><p class="eyebrow">On <time datetime="{{ $date }}">{{ Figures::words($date) }}</time></p><h2 id="ar-open">Open invoices</h2></div></div>
                @if ($invoiceCount === 0)
                    <p>No invoice is open on this date: what is listed above is credit customers hold.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Each open invoice and its age on {{ Figures::words($date) }}, the earliest due first</caption>
                        <thead><tr><th scope="col">Invoice</th><th scope="col">Customer</th><th scope="col">Due</th><th scope="col" class="num">Days past due</th><th scope="col" class="num">Open</th></tr></thead>
                        <tbody>
                            @foreach ($invoices as $invoice)
                                <tr>
                                    <td class="lead"><a class="entry-no" href="{{ route('sales.invoice', $invoice['invoice_id']) }}">{{ $invoice['number'] }}</a>@if ($invoice['carried_in']) <span class="chip">Carried in</span>@endif</td>
                                    <td data-label="Customer"><a href="{{ route('sales.customer', $invoice['contact_id']) }}">{{ $names[$invoice['contact_id']] ?? '' }}</a></td>
                                    <td data-label="Due"><time datetime="{{ $invoice['due_date'] }}">{{ Figures::short($invoice['due_date']) }}</time></td>
                                    <td class="num" data-label="Days past due">{{ $invoice['days_past_due'] }}</td>
                                    <td class="num main-amount" data-label="Open">{{ $total($invoice['open_minor']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($pages > 1)
                        @php($first = ($page - 1) * $perPage + 1)
                        <nav class="pager" aria-label="Pages of open invoices">
                            <p>Open invoices {{ $first }} to {{ $first + count($invoices) - 1 }} of {{ $invoiceCount }}.</p>
                            <div class="cluster">
                                @if ($page > 1)
                                    <a class="button secondary small" href="{{ route('sales.receivables', ['date' => $date, 'page' => $page - 1]) }}#ar-open">Earlier due</a>
                                @endif
                                @if ($page < $pages)
                                    <a class="button secondary small" href="{{ route('sales.receivables', ['date' => $date, 'page' => $page + 1]) }}#ar-open">Later due</a>
                                @endif
                            </div>
                        </nav>
                    @endif
                    <p class="sign-rule">An invoice is <span class="term">overdue</span> from the day after its due date. The CSV holds the aging by customer.</p>
                @endif
            </section>
        @endif
    </div>
@endsection
