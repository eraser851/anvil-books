{{--
    One vendor's payment and the bills it pays (mockups/books-0.11, BM312).
      form, contact, open, vendors, methods  App\Http\Banking\BillPaymentRecord::data()
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@php($left = (int) $form->left())
@foreach ($form->hiddenBeside() as $name => $value)
    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
@endforeach
<div class="doc-head">
    @include('bank.record.fixed', ['id' => 'p-date', 'label' => 'Date paid', 'money' => 'p-account'])
    <div class="field span-2"><label for="p-vendor">Vendor</label><select id="p-vendor" name="vendor" {!! $problems->attributes('p-vendor') !!}>
        <option value="">Choose a vendor</option>
        @foreach ($vendors as [$id, $label])
            <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
        @endforeach
    </select>@include('books.partials.field-error', ['id' => 'p-vendor'])</div>
    @include('bank.record.method', ['ids' => ['p-method', 'p-ref'], 'given' => [$form->method, $form->reference], 'none' => true])
    @include('bank.record.memo', ['id' => 'p-memo', 'memo' => $form->memo])
</div>
@if ($contact === null)
    <div class="panel-inset"><p>Choose the vendor, then Update totals: its open bills are listed here, the oldest due first.</p></div>
@elseif (! Dates::isDate($form->date))
    @foreach ($form->rows as $id => $typed)
        <input type="hidden" name="apply[{{ $id }}]" value="{{ $typed }}">
    @endforeach
    <div class="panel-inset"><p>Give the date, then Update totals: the bills owed on it are listed here, with the amounts as typed.</p></div>
@elseif ($open === [])
    <div class="panel-inset"><p><strong>No open bill: the payment will be kept as a credit.</strong> {{ $contact->name }} is owed nothing on {{ Figures::words($form->date) }}.</p></div>
@else
    <h2 class="field-label">Open bills, the oldest due first</h2>
    @include('expenses.bills.partials.open-bills', ['rows' => $form->rows, 'caption' => "{$contact->name}'s open bills and what this payment applies to each"])
    <p class="help">Filled from the oldest due first; change any amount, then Update totals.</p>
@endif
<dl class="figure-rows doc-totals">
    <div><dt>Payment, the bank's line</dt><dd>{{ Settling::plain($record->amount()) }}</dd></div>
    <div><dt>Applied to bills</dt><dd>{{ Settling::plain($form->applied()) }}</dd></div>
    <div class="total-fig"><dt>Left over</dt><dd>{{ Settling::plain($left) }}</dd></div>
</dl>
@if ($left > 0)
    <div @class(['keep-credit', 'bad' => $problems->field('p-keep') !== null])>
        <label class="choice"><input type="checkbox" id="p-keep" name="keep" value="1" @checked($form->keeps()) {!! $problems->attributes('p-keep') !!}> Keep the rest, {{ Settling::words($left) }}, as a credit with {{ $contact === null ? 'the vendor' : $contact->name }}</label>
        @if ($problems->field('p-keep') !== null)
            @include('books.partials.field-error', ['id' => 'p-keep'])
        @else
            <p class="help">The rest of the payment, kept with the vendor to pay a later bill or to be refunded.</p>
        @endif
    </div>
@endif
<div class="lines-actions"><button type="submit" class="button secondary small" name="action" value="totals">Update totals</button></div>
