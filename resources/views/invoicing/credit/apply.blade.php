@extends('anvil-ui::layouts.app')

{{--
    Apply credit (CreditController; mockups/books-0.7: apply-credit, apply-credit-none,
    apply-credit-refused).
      form          customer, date, rows (invoice id => typed amount), key: as typed
      problems      App\Http\Books\Problems
      contact       the customer, or null
      date          the date of the figures
      credit        the customer's credit on the date, in cents
      credits       label, date, left, url: each credit with something left, oldest first
      open          the open invoices on the date, the oldest due first: invoice, open
      customers     list of [id, label]
      closedThrough the lock date, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Models\Invoice')

@section('title', 'Apply credit')
@section('eyebrow', $contact?->name ?? 'Sales')
@section('heading', 'Apply credit')

@section('content')
    @if ($contact !== null && $credit <= 0 && ! $problems->any())
        <section class="panel empty-state" aria-label="No credit to apply">
            <p><strong>No credit to apply</strong></p>
            <p>{{ $contact->name }} has no credit on {{ Figures::words($date) }}. Credit comes from a payment kept as credit, a void that released a payment, or a credit note larger than what was owed.</p>
            <div class="cluster"><a class="button primary" href="{{ route('sales.payments.create', ['customer' => $contact->id]) }}">Record a payment</a><a class="button secondary" href="{{ route('sales.customer', $contact) }}">Back to the customer</a></div>
        </section>
    @elseif ($contact !== null && $open === [] && ! $problems->any())
        <section class="panel empty-state" aria-label="No open invoice">
            <p><strong>No open invoice</strong></p>
            <p>{{ \App\Ledger\Reasons::sentence(\App\Ledger\Reasons::NO_OPEN_INVOICE) }} {{ $contact->name }} has {{ Settling::words($credit) }} of credit on {{ Figures::words($date) }}: it can pay a later invoice, or be refunded.</p>
            <div class="cluster"><a class="button primary" href="{{ route('sales.refunds.create', ['customer' => $contact->id]) }}">Refund credit</a><a class="button secondary" href="{{ route('sales.customer', $contact) }}">Back to the customer</a></div>
        </section>
    @else
        <p class="page-lead">Use the customer's credit to pay open invoices. Nothing posts: the money lowered receivables when it was received.</p>
        <div class="stack-lg">
            @include('books.partials.problems', ['title' => 'The credit wasn\'t applied.'])
            @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Credit is applied after it.'])

            <form method="post" action="{{ route('sales.credit.apply.store') }}" class="panel" novalidate aria-label="Apply credit">
                @csrf
                <button type="submit" name="action" value="update" hidden tabindex="-1">Update</button>
                <input type="hidden" name="key" value="{{ $form['key'] }}">
                <input type="hidden" name="shown_customer" value="{{ $form['customer'] }}">
                <input type="hidden" name="shown_date" value="{{ $form['date'] }}">
                <div class="form-grid">
                    <div class="field"><label for="ac-customer">Customer</label><select id="ac-customer" name="customer" {!! $problems->attributes('ac-customer') !!}>
                        <option value="">Choose a customer</option>
                        @foreach ($customers as [$id, $label])
                            <option value="{{ $id }}" @selected((string) $id === $form['customer'])>{{ $label }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => 'ac-customer'])</div>
                    <div class="field"><label for="ac-date">Date</label><input type="date" id="ac-date" name="date" value="{{ $form['date'] }}" {!! $problems->attributesWithHelp('ac-date') !!}><p class="help" id="ac-date-help">On or after the invoice's date and the credit's.</p>@include('books.partials.field-error', ['id' => 'ac-date'])</div>
                </div>

                @if ($contact === null)
                    <div class="panel-inset"><p>Choose the customer, then Update: their credit and open invoices are listed here.</p></div>
                @else
                    <dl class="figure-rows">
                        @foreach ($credits as $source)
                            <div><dt>From <a href="{{ $source['url'] }}">{{ $source['label'] }}</a>, <time datetime="{{ $source['date'] }}">{{ Figures::short($source['date']) }}</time></dt><dd>{{ Settling::plain($source['left']) }}</dd></div>
                        @endforeach
                        <div class="total-fig"><dt>Credit on <time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dt><dd>{{ Settling::plain($credit) }}</dd></div>
                    </dl>
                    @if ($open !== [])
                        <table class="amount-table rtable apply-table">
                            <caption class="visually-hidden">Open invoices and the credit applied to each</caption>
                            <thead><tr><th scope="col">Invoice</th><th scope="col">Due</th><th scope="col" class="num">Open</th><th scope="col" class="num">Apply</th></tr></thead>
                            <tbody>
                                @foreach ($open as $row)
                                    @php
                                        $invoice = $row['invoice'];
                                        $field = 'ac-'.$invoice->id;
                                        $due = Dates::plain((string) $invoice->due_date);
                                    @endphp
                                    <tr @class(['bad' => $problems->field($field) !== null])><td class="lead"><a class="entry-no" href="{{ route('sales.invoice', $invoice) }}">{{ $invoice->number }}</a>@if ($invoice->kind === Invoice::KIND_CARRIED_IN) <span class="chip">Carried in</span>@endif</td><td data-label="Due"><time datetime="{{ $due }}">{{ Figures::short($due) }}</time></td><td class="num main-amount" data-label="Open">{{ Settling::plain($row['open']) }}</td><td class="c-apply"><label for="{{ $field }}">Apply to {{ $invoice->number }}</label><input class="amount-in" id="{{ $field }}" name="apply[{{ $invoice->id }}]" inputmode="decimal" autocomplete="off" value="{{ $form['rows'][$invoice->id] ?? '' }}" {!! $problems->attributes($field) !!}>@include('books.partials.field-error', ['id' => $field, 'class' => 'cell-error'])</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p class="help">The oldest credit is used first; Anvil Books records which payment or credit note it came from.</p>
                    @else
                        <div class="panel-inset"><p>{{ $contact->name }} has no open invoice on {{ Figures::words($date) }}.</p></div>
                    @endif
                @endif
                <div class="cluster form-actions">
                    <button type="submit" class="button primary" name="action" value="apply">Apply credit</button>
                    <button type="submit" class="button secondary" name="action" value="update">Update</button>
                    <a class="button secondary" href="{{ $contact === null ? route('sales') : route('sales.customer', $contact) }}">Cancel</a>
                </div>
            </form>
        </div>
    @endif
@endsection
