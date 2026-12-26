@extends('anvil-ui::layouts.app')

{{--
    Record a payment (PaymentsController; mockups/books-0.7: payment-form, payment-leftover,
    payment-credit, payment-over-balance, payment-no-open, payment-closed).
      form          customer, date, amount, method, reference, account, memo, rows (invoice id =>
                    typed amount), keep, key: as typed
      problems      App\Http\Books\Problems
      contact       the customer chosen, or null
      open          the customer's open invoices on the date, the oldest due first: invoice, open
      amount        the payment in cents, or null; applied, left: the sums of the form as typed
      customers     list of [id, label]
      accounts      where it can go: groups of label, options (list of [id, label])
      closedThrough the lock date, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Models\Invoice')

@section('title', 'Record a payment')
@section('eyebrow', 'Sales')
@section('heading', 'Record a payment')

@section('content')
    <p class="page-lead">Money received from a customer. It can pay several invoices at once, part of one, or more than is owed.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The payment wasn\'t recorded.'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Payments dated after it can be recorded.'])

        <form method="post" action="{{ route('sales.payments.store') }}" class="panel" novalidate aria-label="Payment">
            @csrf
            {{-- Enter in a field draws the form again with its sums: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="update" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="key" value="{{ $form['key'] }}">
            <input type="hidden" name="shown_customer" value="{{ $form['customer'] }}">
            <input type="hidden" name="shown_date" value="{{ $form['date'] }}">
            <input type="hidden" name="shown_amount" value="{{ $form['amount'] }}">
            <input type="hidden" name="shown_left" value="{{ $left ?? '' }}">
            <div class="doc-head">
                <div class="field span-2"><label for="p-customer">Customer</label><select id="p-customer" name="customer" {!! $problems->attributes('p-customer') !!}>
                    <option value="">Choose a customer</option>
                    @foreach ($customers as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form['customer'])>{{ $label }}</option>
                    @endforeach
                </select>@include('books.partials.field-error', ['id' => 'p-customer'])</div>
                <div class="field"><label for="p-date">Date received</label><input type="date" id="p-date" name="date" value="{{ $form['date'] }}" {!! $problems->attributes('p-date') !!}>@include('books.partials.field-error', ['id' => 'p-date'])</div>
                <div class="field"><label for="p-amount">Amount</label><input class="amount-in" id="p-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form['amount'] }}" {!! $problems->attributes('p-amount') !!}>@include('books.partials.field-error', ['id' => 'p-amount'])</div>
                <div class="field"><label for="p-method">Method</label><select id="p-method" name="method" {!! $problems->attributesWithHelp('p-method') !!}>
                    @foreach (Settling::METHODS as $value => $label)
                        <option value="{{ $value }}" @selected($value === $form['method'])>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="p-method-help">A label only: nothing is charged or processed.</p>@include('books.partials.field-error', ['id' => 'p-method'])</div>
                <div class="field"><label for="p-ref">Reference</label><input id="p-ref" name="reference" value="{{ $form['reference'] }}" maxlength="100" {!! $problems->attributesWithHelp('p-ref') !!}><p class="help" id="p-ref-help">A check number, for example</p>@include('books.partials.field-error', ['id' => 'p-ref'])</div>
                <div class="field"><label for="p-account">Received into</label><select id="p-account" name="account" {!! count($accounts) > 1 ? $problems->attributesWithHelp('p-account') : $problems->attributes('p-account') !!}>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $accounts, 'chosen' => $form['account']])
                </select>@if (count($accounts) > 1)<p class="help" id="p-account-help">Choose Undeposited funds for a check or cash you will pay in later, with others. A deposit then moves it to the bank.</p>@endif @include('books.partials.field-error', ['id' => 'p-account'])</div>
                <div class="field"><label for="p-memo">Memo</label><input id="p-memo" name="memo" value="{{ $form['memo'] }}" maxlength="500" {!! $problems->attributes('p-memo') !!}>@include('books.partials.field-error', ['id' => 'p-memo'])</div>
            </div>

            @if ($contact === null)
                <div class="panel-inset"><p>Choose the customer, then Update totals: their open invoices are listed here, the oldest due first.</p></div>
            @elseif ($open === [])
                <div class="panel-inset"><p><strong>No open invoices: the payment will be kept as credit.</strong> {{ $contact->name }} owes nothing{{ Dates::isDate($form['date']) ? ' on '.Figures::words($form['date']) : '' }}. A <span class="term">customer credit</span> is money received and not yet applied to an invoice; it can pay a later invoice or be refunded.</p></div>
            @else
                <h2 class="field-label">Open invoices, the oldest due first</h2>
                <table class="amount-table rtable apply-table">
                    <caption class="visually-hidden">{{ $contact->name }}'s open invoices and what this payment applies to each</caption>
                    <thead><tr><th scope="col">Invoice</th><th scope="col">Due</th><th scope="col" class="num">Open</th><th scope="col" class="num">Apply</th></tr></thead>
                    <tbody>
                        @foreach ($open as $row)
                            @php
                                $invoice = $row['invoice'];
                                $field = 'a-'.$invoice->id;
                                $due = Dates::plain((string) $invoice->due_date);
                            @endphp
                            <tr @class(['bad' => $problems->field($field) !== null])><td class="lead"><a class="entry-no" href="{{ route('sales.invoice', $invoice) }}">{{ $invoice->number }}</a>@if ($invoice->kind === Invoice::KIND_CARRIED_IN) <span class="chip">Carried in</span>@endif</td><td data-label="Due"><time datetime="{{ $due }}">{{ Figures::short($due) }}</time></td><td class="num main-amount" data-label="Open">{{ Settling::plain($row['open']) }}</td><td class="c-apply"><label for="{{ $field }}">Apply to {{ $invoice->number }}</label><input class="amount-in" id="{{ $field }}" name="apply[{{ $invoice->id }}]" inputmode="decimal" autocomplete="off" value="{{ $form['rows'][$invoice->id] ?? '' }}" {!! $problems->attributes($field) !!}>@include('books.partials.field-error', ['id' => $field, 'class' => 'cell-error'])</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="help">Filled from the oldest due first; change any amount, then Update totals.</p>
            @endif

            <dl class="figure-rows doc-totals">
                <div><dt>Payment</dt><dd>{{ $amount === null ? '—' : Settling::plain($amount) }}</dd></div>
                <div><dt>Applied to invoices</dt><dd>{{ Settling::plain($applied) }}</dd></div>
                <div class="total-fig"><dt>Left over</dt><dd>{{ $left === null ? '—' : Settling::plain($left) }}</dd></div>
            </dl>

            @if ($left !== null && $left > 0)
                @php $over = Settling::words($left); $whose = $contact === null ? 'the customer\'s' : $contact->name.'\'s'; @endphp
                <div @class(['keep-credit', 'bad' => $problems->field('p-keep') !== null])>
                    <label class="choice"><input type="checkbox" id="p-keep" name="keep" value="1" @checked($form['keep']) {!! $problems->attributes('p-keep') !!}> Keep {{ $over }} as {{ $whose }} credit</label>
                    @if ($problems->field('p-keep') !== null)
                        <p class="error" id="p-keep-error">The payment is {{ $over }} more than it applies. Tick to keep it as credit, or change the amounts.</p>
                    @else
                        <p class="help">The rest of the payment, kept to pay a later invoice or to refund.</p>
                    @endif
                </div>
            @endif

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record the payment</button>
                <button type="submit" class="button secondary" name="action" value="update">Update totals</button>
                <a class="button secondary" href="{{ route('sales') }}">Cancel</a>
            </div>
        </form>
    </div>
@endsection
