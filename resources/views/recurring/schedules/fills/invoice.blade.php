{{--
    What an invoice schedule fills in (mockups/books-0.12, schedule-invoice), as the draft's form draws it.
      form      App\Http\Sales\InvoiceForm; customers, accounts, items, hasItems, taxShown, amounts
      figures   App\Invoicing\InvoiceFigures without tax, or null while a line is not worked out
      taxed     whether a line is taxable: the tax depends on the rate in force on each invoice's date
      save      the button's words
--}}
@use('Anvil\Ui\Icon')
@use('App\Http\Sales\Settling')
<div class="doc-head">
    <div class="field span-2"><label for="d-customer">Customer</label><select id="d-customer" name="customer" {!! $problems->attributesWithHelp('d-customer') !!}>
        <option value="">Choose a customer</option>
        @foreach ($customers as [$id, $label])
            <option value="{{ $id }}" @selected((string) $id === $form->customer)>{{ $label }}</option>
        @endforeach
    </select><p class="help" id="d-customer-help">The issue date is the date due, and the invoice's own due date follows the customer's terms. The number is taken when it is issued.</p>@include('books.partials.field-error', ['id' => 'd-customer'])</div>
</div>
@include('invoicing.partials.draft-lines')
<div class="lines-actions">
    <button type="submit" class="button secondary small" name="action" value="add">{{ Icon::svg('plus') }}<span>Add a line</span></button>
    <button type="submit" class="button secondary small" name="action" value="totals">Update totals</button>
</div>
@if ($figures === null)
    <p class="server-note">The amounts and totals are worked out when you choose Update totals or {{ $save }}. A price left empty is asked for on each draft.</p>
@elseif ($taxed)
    <dl class="figure-rows doc-totals"><div><dt>Subtotal</dt><dd>{{ Settling::plain($figures->subtotalMinor) }}</dd></div><div class="note-fig"><dt>Sales tax: at the rate in force on each invoice's date</dt><dd>Worked out on the draft</dd></div></dl>
@else
    @include('invoicing.partials.doc-totals', ['subtotal' => $figures->subtotalMinor, 'taxBase' => 0, 'tax' => 0, 'total' => $figures->totalMinor, 'rate' => null, 'exempt' => false, 'exemptSales' => 0, 'customer' => ''])
@endif
<div class="doc-foot">
    <div class="field"><label for="d-memo">Private memo</label><textarea id="d-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributesWithHelp('d-memo') !!}>{{ $form->memo }}</textarea><p class="help" id="d-memo-help">For you only: not printed. The note to the customer is the one set in Settings, Invoicing; change it on the draft.</p>@include('books.partials.field-error', ['id' => 'd-memo'])</div>
</div>
