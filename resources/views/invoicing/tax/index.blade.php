@extends('anvil-ui::layouts.app')

{{--
    Sales › Sales tax: the rates, then the summary for chosen dates and its check against the
    sales tax payable account (SalesTaxController@index; mockups/books-0.7: sales-tax,
    sales-tax-negative, sales-tax-empty).
      rates      rate, starts_on, until: earliest first
      startDate  the invoicing start date, or null
      summary    App\Invoicing\SalesTaxSummary::between(), or null when the dates can't be used
      months     SalesTaxSummary::byMonth() for the same dates
      from, to   the dates shown (as typed, when they can't be read)
      title      the dates as a heading ("January to March 2027"), or null
      entryIds   entry number => id, for the other entries the check names
      paymentIds entry number => the id of the sales tax payment it recorded or voided
      asked      from and to, when the dates shown were asked for and have ended: those a payment covers
      problems   App\Http\Books\Problems: the dates that can't be used
--}}

@use('App\Http\Books\Figures')
@use('App\Invoicing\SalesTaxSummary')
@use('App\Support\BooksIcons')
@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')

@php
    $b = static fn (int $minor): string => SalesTaxSummary::bracketed($minor);
    $showSummary = $problems->any() || $rates !== [] || ($summary !== null && ($summary['by_rate'] !== [] || $summary['paid_over'] !== [] || $summary['other_entries'] !== []));
    $belowMonths = array_values(array_filter($months, static fn (array $month): bool => $month['below_zero']));
@endphp

@section('title', 'Sales tax')
@section('heading', 'Sales')
@section('actions')
    @can('record-expenses')
        <a class="button primary" href="{{ route('sales.tax.payments.create', $asked) }}">Record a payment</a>
    @endcan
    @if ($rates !== [])
        @can('manage-sales')
            <a class="button secondary" href="{{ route('sales.tax.create') }}">Add a rate</a>
        @endcan
    @endif
@endsection

@section('content')
    <p class="page-lead">The rate you charge, the tax your invoices charged for any dates, the tax paid over, and the check against the sales tax account.</p>
    @include('invoicing.partials.tabs', ['current' => 'sales.tax'])
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @if (session('refused'))
            <div class="notice danger" role="alert"><strong>The rate wasn't removed.</strong> {{ session('refused') }}</div>
        @endif

        @if ($rates === [])
            <section class="panel empty-state" aria-label="No sales tax rate set">
                {{ BooksIcons::svg('sales') }}
                <p><strong>No sales tax rate set</strong></p>
                <p>If you charge sales tax, add the rate and the date it starts. Without a rate, the Taxable choice is not shown on lines and no tax is charged.</p>
                @can('manage-sales')
                    <div class="cluster"><a class="button primary" href="{{ route('sales.tax.create') }}">Add a rate</a></div>
                @endcan
            </section>
        @else
            <section class="panel" aria-labelledby="tx-rates">
                <div class="panel-heading"><div><p class="eyebrow">One rate at a time</p><h2 id="tx-rates">Sales tax rates</h2></div></div>
                @include('invoicing.tax.partials.rates', ['rates' => $rates, 'removing' => auth()->user()?->can('manage-sales') ?? false])
                <p class="sign-rule">An invoice uses the rate in force on its issue date and keeps its own copy. A rate an invoice was issued at can't be removed or changed; a new rate from a later date replaces it.</p>
            </section>
        @endif

        @if ($showSummary)
            @include('books.partials.problems', ['problems' => $problems, 'title' => 'The summary can\'t be shown for those dates.'])
            <form class="report-controls panel-inset" method="get" action="{{ route('sales.tax') }}" aria-label="Which dates" novalidate>
                <div class="field"><label for="tx-from">From</label><input type="date" id="tx-from" name="from" value="{{ $from }}" {!! $problems->attributes('tx-from') !!}>@include('books.partials.field-error', ['id' => 'tx-from'])</div>
                <div class="field"><label for="tx-to">To</label><input type="date" id="tx-to" name="to" value="{{ $to }}" {!! $problems->attributes('tx-to') !!}>@include('books.partials.field-error', ['id' => 'tx-to'])</div>
                <button type="submit" class="button secondary">Show</button>
                @if ($summary !== null)
                    <a class="button secondary push" href="{{ route('sales.tax', ['from' => $summary['from'], 'to' => $summary['to'], 'format' => 'csv']) }}">Download CSV</a>
                @endif
            </form>
        @endif

        @if ($showSummary && $summary !== null)
            <section class="panel" aria-labelledby="tx-sum">
                <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $summary['from'] }}">{{ Figures::words($summary['from']) }}</time> to <time datetime="{{ $summary['to'] }}">{{ Figures::words($summary['to']) }}</time></p><h2 id="tx-sum">{{ $title }}</h2></div></div>
                @if ($summary['by_rate'] === [])
                    <p>No invoice, credit note or void is dated in these dates, so nothing charged or gave back sales tax.</p>
                @else
                    <div class="stack">
                        @foreach ($summary['by_rate'] as $rate)
                            <table class="amount-table rtable">
                                <caption class="visually-hidden">Sales and tax by kind, {{ $rate['rate'] === null ? 'on documents that charged no rate' : 'at '.$rate['rate'] }}</caption>
                                <thead><tr><th scope="col">@if ($rate['rate'] === null)No rate @else At <span class="rate">{{ $rate['rate'] }}</span>@endif</th><th scope="col" class="num">Invoices</th><th scope="col" class="num">Less credit notes</th><th scope="col" class="num">Less voids</th><th scope="col" class="num">Net</th></tr></thead>
                                <tbody>
                                    @foreach (SalesTaxSummary::FIGURES as $figure)
                                        <tr><th scope="row">{{ SalesTaxSummary::FIGURE_LABELS[$figure] }}</th><td class="num" data-label="Invoices">{{ $b($rate['invoices'][$figure]) }}</td><td class="num" data-label="Less credit notes">{{ $b($rate['credit_notes'][$figure]) }}</td><td class="num" data-label="Less voids">{{ $b($rate['voids'][$figure]) }}</td><td class="num" data-label="Net">{{ $b($rate['net'][$figure]) }}</td></tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @endforeach
                    </div>
                    <ul class="defs">
                        <li><strong>Taxable sales</strong>: lines marked taxable, to customers not marked exempt. <strong>Exempt sales</strong>: taxable lines to a tax-exempt customer. <strong>Non-taxable</strong>: lines not marked taxable.</li>
                        <li>{{ SalesTaxSummary::HOW_DOCUMENTS_COUNT }}</li>
                    </ul>
                @endif
                @if ($summary['below_zero'])
                    @php
                        $charged = array_sum(array_map(static fn (array $rate): int => $rate['invoices']['tax'], $summary['by_rate']));
                        $given = array_sum(array_map(static fn (array $rate): int => $rate['credit_notes']['tax'] + $rate['voids']['tax'], $summary['by_rate']));
                    @endphp
                    <div class="notice info" role="status"><strong>{{ $summary['below_zero_sentence'] }}</strong> Credit notes and voids dated in these dates gave back {{ Figures::money(Money::ofMinor($given)) }} of tax, more than the invoices dated in them charged ({{ Figures::money(Money::ofMinor($charged)) }}). It is shown as it is; whether to carry it to the next return is for your state's rules or your accountant.</div>
                @endif
            </section>

            @if (count($months) > 1)
                <section class="panel" aria-labelledby="tx-months">
                    <div class="panel-heading"><div><p class="eyebrow">The same dates</p><h2 id="tx-months">By month</h2></div></div>
                    <div class="table-wrap">
                        <table class="amount-table rtable">
                            <caption class="visually-hidden">Net sales and tax for each month between the two dates</caption>
                            <thead><tr><th scope="col">Month</th>@foreach (SalesTaxSummary::FIGURES as $figure)<th scope="col" class="num">{{ SalesTaxSummary::FIGURE_LABELS[$figure] }}</th>@endforeach</tr></thead>
                            <tbody>
                                @foreach ($months as $month)
                                    @php($monthTitle = \App\Http\Controllers\Sales\SalesTaxController::period($month['from'], $month['to']))
                                    <tr>
                                        <td class="lead"><a href="{{ route('sales.tax', ['from' => $month['from'], 'to' => $month['to']]) }}">{{ $monthTitle }}</a>@if ($month['below_zero']) <span class="chip warn">Below zero</span>@endif</td>
                                        @foreach (SalesTaxSummary::FIGURES as $figure)
                                            <td class="num" data-label="{{ SalesTaxSummary::FIGURE_LABELS[$figure] }}">{{ $b($month['net'][$figure]) }}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><td class="full">{{ $title }}</td>@foreach (SalesTaxSummary::FIGURES as $figure)<td class="num" data-label="{{ SalesTaxSummary::FIGURE_LABELS[$figure] }}">{{ $b($summary['net'][$figure]) }}</td>@endforeach</tr></tfoot>
                        </table>
                    </div>
                    @foreach ($belowMonths as $month)
                        <p class="disabled-note"><strong>{{ \App\Http\Controllers\Sales\SalesTaxController::period($month['from'], $month['to']) }}.</strong> {{ $month['below_zero_sentence'] }} A credit note or void dated that month gave back more tax than its invoices charged. It is shown as it is; whether to carry it to the next return is for your state's rules or your accountant.</p>
                    @endforeach
                    <p class="sign-rule">Each month is the net: invoices less credit notes and voids, as above. {{ SalesTaxSummary::HOW_BRACKETS_READ }}</p>
                </section>
            @endif

            <section class="panel" aria-labelledby="tx-paid">
                <div class="panel-heading"><div><p class="eyebrow">Sales tax payments dated in these dates</p><h2 id="tx-paid">Paid over</h2></div></div>
                @if ($summary['paid_over'] === [])
                    <p>No sales tax payment is dated in these dates.</p>
                @else
                    <div class="table-wrap">
                        <table class="amount-table rtable">
                            <caption class="visually-hidden">The sales tax payments dated in these dates</caption>
                            <thead><tr><th scope="col">Payment</th><th scope="col">Date</th><th scope="col">Covers</th><th scope="col" class="num">Paid over</th><th scope="col" class="num">Other lines</th><th scope="col" class="num">Total</th></tr></thead>
                            <tbody>
                                @foreach ($summary['paid_over'] as $payment)
                                    <tr><td class="lead">@if (isset($paymentIds[$payment['entry']]))<a class="entry-no" href="{{ route('expenses.show', $paymentIds[$payment['entry']]) }}">{{ $payment['payment'] }}</a>@else{{ $payment['payment'] }}@endif, {{ $payment['agency'] }} ({{ $payment['entry'] }})</td><td data-label="Date"><time datetime="{{ $payment['date'] }}">{{ Figures::short($payment['date']) }}</time></td><td data-label="Covers"><time datetime="{{ $payment['covers'][0] }}">{{ Figures::short($payment['covers'][0]) }}</time> to <time datetime="{{ $payment['covers'][1] }}">{{ Figures::short($payment['covers'][1]) }}</time></td><td class="num" data-label="Paid over">{{ $b($payment['paid_over']) }}</td><td class="num" data-label="Other lines">{{ $b($payment['other_lines']) }}</td><td class="num" data-label="Total">{{ $b($payment['total']) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="sign-rule">Tax paid over lowers sales tax payable. Other lines are the business's own expense and do not move it. {{ SalesTaxSummary::HOW_PAYMENTS_COUNT }}</p>
                @endif
            </section>

            <section class="panel" aria-labelledby="tx-check">
                @if ($summary['account'] === null)
                    <div class="panel-heading"><div><p class="eyebrow">The account check</p><h2 id="tx-check">Sales tax payable</h2></div></div>
                    <p>No account holds the sales tax payable role, so there is no account to check the summary against. The role is set on an account in the chart.</p>
                @else
                    @php($code = $summary['account']['code'])
                    <div class="panel-heading"><div><p class="eyebrow">The account check</p><h2 id="tx-check">{{ $code }} {{ $summary['account']['name'] }}</h2></div></div>
                    <dl class="figure-rows">
                        <div><dt>Net sales tax charged, above</dt><dd>{{ $b($summary['net']['tax']) }}</dd></div>
                        <div><dt>{{ $code }} moved by the invoices, credit notes and voids in these dates</dt><dd>{{ $b($summary['account_moved_by_documents']) }}</dd></div>
                        <div><dt>Less paid over by sales tax payments in these dates</dt><dd>{{ $b(-$summary['paid_over_total']) }}</dd></div>
                        @foreach ($summary['other_entries'] as $entry)
                            <div><dt>@if (isset($entryIds[$entry['entry']]))<a class="entry-no" href="{{ route('journal.entry', $entryIds[$entry['entry']]) }}">{{ $entry['entry'] }}</a>@else{{ $entry['entry'] }}@endif, <time datetime="{{ $entry['date'] }}">{{ Figures::short($entry['date']) }}</time>: {{ $entry['memo'] }}</dt><dd>{{ $b($entry['amount']) }}</dd></div>
                        @endforeach
                        <div class="total-fig"><dt>{{ $code }} moved in all</dt><dd>{{ $b($summary['account_moved']) }}</dd></div>
                        <div><dt>{{ $code }} before these dates</dt><dd>{{ $b($summary['balance_before']) }}</dd></div>
                        <div class="total-fig"><dt>{{ $code }} on <time datetime="{{ $summary['to'] }}">{{ Figures::words($summary['to']) }}</time></dt><dd>{{ $b($summary['balance']) }}</dd></div>
                    </dl>
                    @if ($summary['agrees'])
                        <p class="lock-line">{{ Icon::svg('check') }}<span>{{ SalesTaxSummary::MOVED_THE_SAME }}@if ($summary['other_entries'] !== []) It also moved by something else, named above: {{ Figures::count(count($summary['other_entries']), 'other entry', 'other entries') }}, such as tax paid over by a journal entry.@endif</span></p>
                    @elseif ($summary['difference'] === 0)
                        <div class="notice danger" role="alert"><strong>Sales tax payable didn't move by what the sales tax payments paid over.</strong> The payments paid over {{ $b($summary['paid_over_total']) }}; their entries lowered {{ $code }} by {{ $b($summary['account_moved_by_payments']) }}. Run the ledger check in Settings › About.</div>
                    @else
                        <div class="notice danger" role="alert"><strong>Sales tax payable didn't move by the same amount from invoicing.</strong> The summary's net tax is {{ $b($summary['net']['tax']) }}; the invoices, credit notes and voids moved {{ $code }} by {{ $b($summary['account_moved_by_documents']) }}, a difference of {{ $b($summary['difference']) }}. Run the ledger check in Settings › About.</div>
                    @endif
                    <p class="sign-rule">{{ SalesTaxSummary::HOW_BRACKETS_READ }}</p>
                @endif
            </section>
        @endif

        <section class="panel" aria-labelledby="tx-not">
            <div class="panel-heading"><div><p class="eyebrow">What Anvil Books does not do</p><h2 id="tx-not">About sales tax</h2></div></div>
            <div class="stack-sm">
                <p>{{ SalesTaxSummary::WHAT_ANVIL_DOES }}</p>
                <p>{{ SalesTaxSummary::WHAT_ANVIL_DOES_NOT_DO }}</p>
            </div>
        </section>
    </div>
@endsection
