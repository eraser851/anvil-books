@extends('anvil-ui::layouts.app')

{{--
    A customer's statement between two dates (StatementsController; mockups/books-0.7,
    statement), its PDF made when asked.
      statement  App\Invoicing\Statements::for(), or null (no customer chosen yet, or
                 something on the form can't be used)
      contact    the customer, or null
      customers  the customers to choose from
      from, to   the dates shown (as typed, when they can't be read)
      problems   App\Http\Books\Problems
      startDate  the invoicing start date, or null
--}}

@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')
@use('App\Http\Controllers\Books\ReportsController')
@use('App\Support\BooksIcons')

@php
    $cell = static fn (int $minor): string => $minor === 0 ? '' : Money::ofMinor($minor)->plain();
    $balance = static fn (int $minor): string => $minor < 0 ? '('.Money::ofMinor(abs($minor))->plain().')' : Money::ofMinor($minor)->plain();
    $routes = ['invoice' => 'sales.invoice', 'credit_note' => 'sales.credit-note', 'customer_payment' => 'sales.payment', 'customer_refund' => 'sales.refund', 'write_off' => 'sales.write-off'];
    $business = ReportsController::business();
@endphp

@section('title', $contact === null ? 'Statement' : 'Statement, '.$contact->name)
@section('eyebrow', $contact === null ? 'Sales' : $contact->name)
@section('heading', 'Statement')

@section('content')
    <p class="page-lead">A <span class="term">statement</span> is one customer's activity between two dates, with the balance before and after.</p>
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        @include('books.partials.problems', ['problems' => $problems, 'title' => 'The statement can\'t be shown.'])

        <form class="report-controls panel-inset" method="get" action="{{ route('sales.statement') }}" aria-label="Which customer and dates" novalidate>
            <div class="field wide"><label for="st-customer">Customer</label><select id="st-customer" name="customer" {!! $problems->attributes('st-customer') !!}><option value="">Choose a customer</option>@foreach ($customers as $customer)<option value="{{ $customer->id }}" @selected($contact?->id === $customer->id)>{{ $customer->name }}@if ($customer->retired_at !== null) (retired)@endif</option>@endforeach</select>@include('books.partials.field-error', ['id' => 'st-customer'])</div>
            <div class="field"><label for="st-from">From</label><input type="date" id="st-from" name="from" value="{{ $from }}" {!! $problems->attributes('st-from') !!}>@include('books.partials.field-error', ['id' => 'st-from'])</div>
            <div class="field"><label for="st-to">To</label><input type="date" id="st-to" name="to" value="{{ $to }}" {!! $problems->attributes('st-to') !!}>@include('books.partials.field-error', ['id' => 'st-to'])</div>
            <button type="submit" class="button secondary">Show</button>
            @if ($statement !== null)
                <a class="button secondary push" href="{{ route('sales.statement.pdf', ['customer' => $contact->id, 'from' => $statement['from'], 'to' => $statement['to'], 'download' => 1]) }}">{{ Icon::svg('download') }}<span>Download PDF</span></a>
                <a class="button secondary" href="{{ route('sales.statement.pdf', ['customer' => $contact->id, 'from' => $statement['from'], 'to' => $statement['to']]) }}">{{ BooksIcons::svg('print') }}<span>Print</span></a>
            @endif
        </form>

        @if ($statement === null && ! $problems->any())
            <p>Choose a customer and two dates, then Show. The PDF is made when you ask for it, from the same figures.</p>
        @endif

        @if ($statement !== null)
            @php
                $before = Dates::addDays($statement['from'], -1);
                $name = $statement['customer']['name'];
            @endphp
            <section class="panel customer-statement" aria-labelledby="st-head">
                <div class="statement-head"><p class="business">{{ $business }}</p><p class="title" id="st-head">Statement for {{ $name }}</p><p class="when"><time datetime="{{ $statement['from'] }}">{{ Figures::words($statement['from']) }}</time> to <time datetime="{{ $statement['to'] }}">{{ Figures::words($statement['to']) }}</time></p></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">{{ $name }}'s activity between the two dates, with the balance after each line</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">What</th><th scope="col">Document</th><th scope="col" class="num">Charges</th><th scope="col" class="num">Credits</th><th scope="col" class="num">Balance</th></tr></thead>
                    <tbody>
                        <tr class="group-row"><th scope="row" colspan="5">Balance on <time datetime="{{ $before }}">{{ Figures::words($before) }}</time></th><td class="num">{{ $balance($statement['balance_before_minor']) }}</td></tr>
                        @foreach ($statement['lines'] as $line)
                            @php($route = $routes[$line['document_type'] ?? ''] ?? null)
                            <tr>
                                <td data-label="Date"><time datetime="{{ $line['date'] }}">{{ Figures::short($line['date']) }}</time></td>
                                <td data-label="What">{{ $line['what'] }}</td>
                                <td class="full" data-label="Document">@if ($route !== null && $line['document_id'] !== null)<a href="{{ route($route, $line['document_id']) }}">{{ $line['document'] }}</a>@else<a class="entry-no" href="{{ route('journal.entry', $line['entry_id']) }}">{{ $line['entry'] }}</a> {{ $line['document'] }}@endif</td>
                                <td class="num" data-label="Charges">{{ $cell($line['charges_minor']) }}</td>
                                <td class="num" data-label="Credits">{{ $cell($line['credits_minor']) }}</td>
                                <td class="num" data-label="Balance">{{ $balance($line['balance_minor']) }}</td>
                            </tr>
                        @endforeach
                        @if ($statement['lines'] === [])
                            <tr><td class="full" colspan="6">Nothing moved {{ $name }}'s balance between these dates.</td></tr>
                        @endif
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full">Balance on <time datetime="{{ $statement['to'] }}">{{ Figures::short($statement['to']) }}</time></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num" data-label="Balance">{{ $balance($statement['balance_after_minor']) }}</td></tr></tfoot>
                </table>
                @if ($statement['difference_minor'] !== 0)
                    <div class="notice danger" role="alert"><strong>The balance doesn't equal the receivables account.</strong> On {{ Figures::words($statement['to']) }} the receivables account holds {{ Figures::money(Money::ofMinor($statement['receivables_after_minor'])) }} for {{ $name }}; this statement ends at {{ Figures::money(Money::ofMinor($statement['balance_after_minor'])) }}. Run the ledger check in Settings › About.</div>
                @endif
                <dl class="figure-rows">
                    <div><dt>Amount due on {{ Figures::words($statement['to']) }}</dt><dd>{{ Figures::money(Money::ofMinor($statement['amount_due_minor'])) }}</dd></div>
                    @if ($statement['credit_minor'] !== 0)
                        <div><dt>Credit held on {{ Figures::words($statement['to']) }}</dt><dd>{{ Figures::money(Money::ofMinor($statement['credit_minor'])) }}</dd></div>
                    @endif
                </dl>
                <p class="sign-rule">A balance in brackets is credit the customer holds. Applying credit or a payment to an invoice moves no balance, so it is not a line here; what paid which invoice between these dates is listed below.</p>
            </section>

            @if ($statement['applications'] !== [])
                <section class="panel" aria-labelledby="st-applied">
                    <div class="panel-heading"><div><p class="eyebrow">Moves no balance</p><h2 id="st-applied">What paid which invoice</h2></div></div>
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Payments, credit and write-offs applied to {{ $name }}'s invoices between the two dates</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Invoice</th><th scope="col">From</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($statement['applications'] as $application)
                                <tr>
                                    <td class="lead"><time datetime="{{ $application['date'] }}">{{ Figures::short($application['date']) }}</time></td>
                                    <td data-label="Invoice">{{ $application['invoice'] }}</td>
                                    <td data-label="From">{{ $application['from'] }}@if ($application['reason'] !== null && $application['reason'] !== '') ({{ $application['reason'] }})@endif</td>
                                    <td class="num main-amount" data-label="Amount">{{ $application['amount_minor'] < 0 ? Money::MINUS : '' }}{{ Money::ofMinor(abs($application['amount_minor']))->plain() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="sign-rule">An amount below zero is one released again: by a void, or a write-off undone.</p>
                </section>
            @endif

            @if ($statement['open_invoices'] !== [])
                <section class="panel" aria-labelledby="st-open">
                    <div class="panel-heading"><div><p class="eyebrow">On <time datetime="{{ $statement['to'] }}">{{ Figures::words($statement['to']) }}</time></p><h2 id="st-open">Open invoices</h2></div></div>
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">{{ $name }}'s open invoices on {{ Figures::words($statement['to']) }}</caption>
                        <thead><tr><th scope="col">Invoice</th><th scope="col">Due</th><th scope="col" class="num">Days past due</th><th scope="col" class="num">Open</th></tr></thead>
                        <tbody>
                            @foreach ($statement['open_invoices'] as $invoice)
                                <tr>
                                    <td class="lead"><a class="entry-no" href="{{ route('sales.invoice', $invoice['invoice_id']) }}">{{ $invoice['number'] }}</a>@if ($invoice['carried_in']) <span class="chip">Carried in</span>@endif</td>
                                    <td data-label="Due"><time datetime="{{ $invoice['due_date'] }}">{{ Figures::short($invoice['due_date']) }}</time></td>
                                    <td class="num" data-label="Days past due">{{ $invoice['days_past_due'] }}</td>
                                    <td class="num main-amount" data-label="Open">{{ $balance($invoice['open_minor']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>
            @endif
        @endif
    </div>
@endsection
