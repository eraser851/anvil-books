{{--
    One customer's payment, on their open invoices.
      form, contact, open, customers, applied, left  App\Http\Banking\PaymentRecord::data()
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
<input type="hidden" name="shown_customer" value="{{ $form['customer'] }}">
<input type="hidden" name="shown_date" value="{{ $form['date'] }}">
<input type="hidden" name="shown_left" value="{{ $left }}">
<div class="doc-head">
    @include('bank.record.fixed', ['id' => 'p-date', 'label' => 'Date received', 'money' => 'p-account'])
    <div class="field span-2"><label for="p-customer">Customer</label><select id="p-customer" name="customer" {!! $problems->attributes('p-customer') !!}>
        <option value="">Choose a customer</option>
        @foreach ($customers as [$id, $label])
            <option value="{{ $id }}" @selected((string) $id === $form['customer'])>{{ $label }}</option>
        @endforeach
    </select>@include('books.partials.field-error', ['id' => 'p-customer'])</div>
    @include('bank.record.method', ['ids' => ['p-method', 'p-ref'], 'given' => [$form['method'], $form['reference']], 'methods' => Settling::METHODS, 'none' => false])
    @include('bank.record.memo', ['id' => 'p-memo', 'memo' => $form['memo']])
</div>
@if ($contact === null)
    <div class="panel-inset"><p>Choose the customer, then Update totals: their open invoices are listed here, the oldest due first.</p></div>
@elseif ($open === [])
    <div class="panel-inset"><p><strong>No open invoices: the payment will be kept as credit.</strong> {{ $contact->name }} owes nothing{{ Dates::isDate($form['date']) ? ' on '.Figures::words($form['date']) : '' }}.</p></div>
@else
    <h2 class="field-label">Open invoices, the oldest due first</h2>
    <table class="amount-table rtable apply-table">
        <caption class="visually-hidden">{{ $contact->name }}'s open invoices and what this payment applies to each</caption>
        <thead><tr><th scope="col">Invoice</th><th scope="col">Due</th><th scope="col" class="num">Open</th><th scope="col" class="num">Apply</th></tr></thead>
        <tbody>
            @foreach ($open as ['invoice' => $invoice, 'open' => $owed])
                @php
                    $field = 'a-'.$invoice->id;
                    $due = Dates::plain((string) $invoice->due_date);
                @endphp
                <tr @class(['bad' => $problems->field($field) !== null])><td class="lead"><a class="entry-no" href="{{ route('sales.invoice', $invoice) }}">{{ $invoice->number }}</a></td><td data-label="Due"><time datetime="{{ $due }}">{{ Figures::short($due) }}</time></td><td class="num main-amount" data-label="Open">{{ Settling::plain($owed) }}</td><td class="c-apply"><label for="{{ $field }}">Apply to {{ $invoice->number }}</label><input class="amount-in" id="{{ $field }}" name="apply[{{ $invoice->id }}]" inputmode="decimal" autocomplete="off" value="{{ $form['rows'][$invoice->id] ?? '' }}" {!! $problems->attributes($field) !!}>@include('books.partials.field-error', ['id' => $field, 'class' => 'cell-error'])</td></tr>
            @endforeach
        </tbody>
    </table>
    <p class="help">Filled from the oldest due first; change any amount, then Update totals.</p>
@endif
<dl class="figure-rows doc-totals">
    <div><dt>Payment, the bank's line</dt><dd>{{ Settling::plain($record->amount()) }}</dd></div>
    <div><dt>Applied to invoices</dt><dd>{{ Settling::plain($applied) }}</dd></div>
    <div class="total-fig"><dt>Left over</dt><dd>{{ Settling::plain($left) }}</dd></div>
</dl>
@if ($left > 0)
    <div @class(['keep-credit', 'bad' => $problems->field('p-keep') !== null])>
        <label class="choice"><input type="checkbox" id="p-keep" name="keep" value="1" @checked($form['keep']) {!! $problems->attributes('p-keep') !!}> Keep {{ Settling::words($left) }} as {{ $contact === null ? 'the customer' : $contact->name }}'s credit</label>
        @if ($problems->field('p-keep') !== null)
            <p class="error" id="p-keep-error">The payment is {{ Settling::words($left) }} more than it applies. Tick to keep it as credit, or change the amounts.</p>
        @else
            <p class="help">The rest of the payment, kept to pay a later invoice or to refund.</p>
        @endif
    </div>
@endif
<div class="lines-actions"><button type="submit" class="button secondary small" name="action" value="totals">Update totals</button></div>
