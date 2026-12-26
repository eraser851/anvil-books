@extends('anvil-ui::layouts.app')

{{--
    Settings › Invoicing › Carried-in items (CarryInController; mockups/books-0.7: carry-in,
    carry-in-first, carry-in-difference).
      values       customer, number, issue_date, due_date, amount, key: as typed
      problems     App\Http\Books\Problems
      credit       whether the refused form was a credit
      startDate    the invoicing start date, or null
      on           the day the check is made on (the day before the start), or null
      rows         the check: contact_id => name, carried_in_invoices, carried_in_credits, net,
                   receivables, difference (cents)
      matches      whether every customer matches
      invoices     the carried-in invoices; credits the carried-in credits
      customers    the customers to choose from: [id, label]
      receivables  the receivables account, or null
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $plain = static fn (int $minor): string => ($minor < 0 ? Money::MINUS : '').Money::ofMinor($minor)->plain();
    $account = $receivables === null ? 'receivables' : $receivables->code.' '.$receivables->name;
    $first = $invoices->isEmpty() && $credits->isEmpty();
@endphp

@section('title', 'Carried-in items')
@section('eyebrow', 'Settings')
@section('heading', 'Carried-in items')

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @include('books.partials.problems', ['title' => $credit ? 'The credit wasn\'t entered.' : 'The invoice wasn\'t carried in.'])

        @if ($startDate === null)
            <div class="notice info" role="status"><strong>Invoicing has no start date yet.</strong> Carried-in items are the invoices and credits still open the day before it, so set it first: <a href="{{ route('invoicing-settings.edit') }}">Settings, Invoicing</a>.</div>
        @else
            @if ($first)
                <div class="notice info" role="status"><strong>What a carried-in item is.</strong> An invoice or a credit from before <time datetime="{{ $startDate }}">{{ Figures::words($startDate) }}</time>, the day you start invoicing here, that is still open. You enter what is still owed on it, so a payment can be applied to it and the aging is right from the first day. It posts nothing: your opening balances already hold it in {{ $account }}. No PDF is made for it.</div>
            @endif
            @if ($matches)
                <div class="notice success" role="status"><strong>Every customer matches.</strong> On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>, carried-in items equal receivables for each customer.</div>
            @else
                <div class="notice warning" role="status"><strong>Carried-in items don't yet match receivables.</strong> On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>, the day before invoicing starts, each customer's carried-in invoices less their carried-in credits should equal what {{ $account }} holds for them. The difference is shown per customer until it is zero.</div>
            @endif

            <form method="post" action="{{ route('invoicing-settings.carry-in.store') }}" class="panel" novalidate aria-labelledby="ci-add">
                @csrf
                <input type="hidden" name="request_key" value="{{ $values['key'] }}">
                <div class="panel-heading"><div><h2 id="ci-add">Add a carried-in invoice</h2></div></div>
                <div class="doc-head">
                    <div class="field span-2"><label for="ci-customer">Customer</label><select id="ci-customer" name="customer" {!! $problems->attributes('ci-customer') !!}>
                        <option value="">Choose a customer</option>
                        @foreach ($customers as [$id, $label])
                            <option value="{{ $id }}" @selected((string) $id === $values['customer'])>{{ $label }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => 'ci-customer'])</div>
                    <div class="field"><label for="ci-number">Its number in the old books</label><input id="ci-number" name="number" maxlength="500" value="{{ $values['number'] }}" {!! $problems->attributesWithHelp('ci-number') !!}><p class="help" id="ci-number-help">For a credit, a note to know it by.</p>@include('books.partials.field-error', ['id' => 'ci-number'])</div>
                    <div class="field"><label for="ci-issued">Issue date</label><input type="date" id="ci-issued" name="issue_date" value="{{ $values['issue_date'] }}" {!! $problems->attributesWithHelp('ci-issued') !!}><p class="help" id="ci-issued-help">For a credit, its date. On or before {{ Figures::words(Dates::addDays($startDate, -1)) }}.</p>@include('books.partials.field-error', ['id' => 'ci-issued'])</div>
                    <div class="field"><label for="ci-due">Due date</label><input type="date" id="ci-due" name="due_date" value="{{ $values['due_date'] }}" {!! $problems->attributesWithHelp('ci-due') !!}><p class="help" id="ci-due-help">Not needed for a credit.</p>@include('books.partials.field-error', ['id' => 'ci-due'])</div>
                    <div class="field"><label for="ci-amount">Amount still owed</label><input class="amount-in" id="ci-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $values['amount'] }}" {!! $problems->attributesWithHelp('ci-amount') !!}><p class="help" id="ci-amount-help">For a credit, what the customer can still use.</p>@include('books.partials.field-error', ['id' => 'ci-amount'])</div>
                </div>
                <div class="cluster form-actions"><button type="submit" class="button primary">Add the invoice</button><button type="submit" class="button secondary" name="kind" value="credit">Add a credit instead</button></div>
                <p class="sign-rule">A carried-in item is never changed or withdrawn. One entered by mistake is cancelled by its opposite, which posts nothing either: a carried-in credit applied to the invoice, or a carried-in invoice the credit is applied to.</p>
            </form>

            @if (! $first)
                <section class="panel" aria-labelledby="ci-list">
                    <div class="panel-heading"><div><p class="eyebrow">{{ $invoices->count() }} entered</p><h2 id="ci-list">Carried-in invoices</h2></div></div>
                    @if ($invoices->isEmpty())
                        <p>None yet.</p>
                    @else
                        <table class="amount-table rtable">
                            <caption class="visually-hidden">Carried-in invoices</caption>
                            <thead><tr><th scope="col">Old number</th><th scope="col">Customer</th><th scope="col">Issued</th><th scope="col">Due</th><th scope="col" class="num">Still owed</th></tr></thead>
                            <tbody>
                                @foreach ($invoices as $invoice)
                                    @php
                                        $issued = Dates::plain((string) $invoice->issue_date);
                                    @endphp
                                    @php
                                        $due = Dates::plain((string) $invoice->due_date);
                                    @endphp
                                    <tr>
                                        <td class="lead"><a href="{{ route('sales.invoice', $invoice) }}">{{ $invoice->number }}</a></td>
                                        <td data-label="Customer">{{ $invoice->bill_to_name }}</td>
                                        <td data-label="Issued"><time datetime="{{ $issued }}">{{ Figures::short($issued) }}</time></td>
                                        <td data-label="Due"><time datetime="{{ $due }}">{{ Figures::short($due) }}</time></td>
                                        <td class="num main-amount" data-label="Still owed">{{ $plain((int) $invoice->total_minor) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><td class="full">Total</td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Still owed">{{ $plain((int) $invoices->sum('total_minor')) }}</td></tr></tfoot>
                        </table>
                    @endif
                    @if ($credits->isEmpty())
                        <p class="sign-rule">Carried-in credits: none.</p>
                    @else
                        <table class="amount-table rtable">
                            <caption>Carried-in credits</caption>
                            <thead><tr><th scope="col">Number</th><th scope="col">Customer</th><th scope="col">Date</th><th scope="col">Note</th><th scope="col" class="num">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($credits as $note)
                                    @php
                                        $dated = Dates::plain((string) $note->credit_date);
                                    @endphp
                                    <tr>
                                        <td class="lead"><a href="{{ route('sales.credit-note', $note) }}">{{ $note->number }}</a></td>
                                        <td data-label="Customer">{{ $note->bill_to_name }}</td>
                                        <td data-label="Date"><time datetime="{{ $dated }}">{{ Figures::short($dated) }}</time></td>
                                        <td data-label="Note">{{ $note->reason }}</td>
                                        <td class="num main-amount" data-label="Amount">{{ $plain((int) $note->total_minor) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </section>
            @endif

            @if (! $first && $rows !== [])
                <section class="panel" aria-labelledby="ci-check">
                    <div class="panel-heading"><div><p class="eyebrow">On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time></p><h2 id="ci-check">The check against receivables</h2></div></div>
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Carried-in items against receivables by customer</caption>
                        <thead><tr><th scope="col">Customer</th><th scope="col" class="num">Carried in</th><th scope="col" class="num">Receivables</th><th scope="col" class="num">Difference</th><th scope="col">Check</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr @if ($row['difference'] !== 0) class="bad" @endif>
                                    <td class="lead">{{ $row['name'] }}</td>
                                    <td class="num" data-label="Carried in">{{ $plain($row['net']) }}</td>
                                    <td class="num" data-label="Receivables">{{ $plain($row['receivables']) }}</td>
                                    <td class="num" data-label="Difference">{{ $plain($row['difference']) }}</td>
                                    <td data-label="Check">@if ($row['difference'] === 0)<span class="chip ok">Matches</span>@else<span class="chip off">Differs</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="sign-rule">"Carried in" is a customer's carried-in invoices less their carried-in credits. A difference above zero: receivables hold more, so an invoice is still to be carried in; below zero, less.</p>
                </section>
            @endif
        @endif
    </div>
@endsection
