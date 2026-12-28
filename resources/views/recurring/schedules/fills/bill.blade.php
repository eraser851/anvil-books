{{--
    What a bill schedule fills in (mockups/books-0.12, schedule-bill), as the bill's form draws it.
      form  App\Http\Expenses\ExpenseForm; vendors, chart, lineAccounts, placed; save: the button's words
--}}
<input type="hidden" name="vendor_shown" value="{{ $form->vendorShown }}">
<input type="hidden" name="filled" value="{{ $form->filled }}">
<div class="doc-head">
    <div class="field span-2"><label for="b-vendor">Vendor</label><select id="b-vendor" name="vendor" {!! $problems->attributes('b-vendor') !!}>
        <option value="">Choose a vendor</option>
        @foreach ($vendors as [$id, $label])
            <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
        @endforeach
    </select>@include('books.partials.field-error', ['id' => 'b-vendor'])</div>
    <div class="field"><label for="b-amount">Amount</label><input class="amount-in" id="b-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $problems->attributesWithHelp('b-amount') !!}><p class="help" id="b-amount-help">Leave it empty if it changes: the bill form then asks for it.</p>@include('books.partials.field-error', ['id' => 'b-amount'])</div>
    <div class="field span-2"><label for="b-memo">Memo</label><textarea id="b-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('b-memo') !!}>{{ $form->memo }}</textarea>@include('books.partials.field-error', ['id' => 'b-memo'])</div>
</div>
<p class="help">Not kept here: the vendor's number, which you type from each bill. The bill date is the date due, and the bill's own due date follows the vendor's terms.</p>
<h2 class="field-label">What it is for</h2>
@include('expenses.partials.lines', ['caption' => 'The bill\'s lines: what it is for'])
@include('expenses.partials.placed', ['amount' => 'Bill', 'button' => $save])
