{{--
    What an expense schedule fills in (mockups/books-0.12, schedule-expense, schedule-draw), as the expense's form draws it.
      form  App\Http\Expenses\ExpenseForm; vendors, moneyAccounts, methods, chart, lineAccounts, placed; save: the button's words
--}}
@use('App\Http\Books\Choices')
@php
    // An account the schedule names that is offered no more is still shown, so that nothing is changed unseen.
    $moneyOffered = array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $moneyAccounts)));
    $sentMoney = $form->money === '' || in_array($form->money, $moneyOffered, true) ? null : $chart->get((int) $form->money);
@endphp
<input type="hidden" name="vendor_shown" value="{{ $form->vendorShown }}">
<input type="hidden" name="filled" value="{{ $form->filled }}">
<div class="doc-head">
    <div class="field"><label for="x-money">Paid from</label><select id="x-money" name="account" {!! $problems->attributes('x-money') !!}>
        <option value="">Choose an account</option>
        @include('expenses.partials.options', ['groups' => $moneyAccounts, 'chosen' => $form->money])
        @if ($sentMoney !== null)
            <optgroup label="As sent, not offered"><option value="{{ $sentMoney->id }}" selected>{{ Choices::accountLabel($sentMoney) }}</option></optgroup>
        @endif
    </select>@include('books.partials.field-error', ['id' => 'x-money'])</div>
    <div class="field span-2"><label for="x-vendor">Vendor</label><select id="x-vendor" name="vendor" {!! $problems->attributes('x-vendor') !!}>
        <option value="">No vendor</option>
        @foreach ($vendors as [$id, $label])
            <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
        @endforeach
    </select>@include('books.partials.field-error', ['id' => 'x-vendor'])</div>
    <div class="field"><label for="x-method">Method</label><select id="x-method" name="method" {!! $problems->attributesWithHelp('x-method') !!}>
        <option value="">Not given</option>
        @foreach ($methods as $method => $label)
            <option value="{{ $method }}" @selected($method === $form->method)>{{ $label }}</option>
        @endforeach
    </select><p class="help" id="x-method-help">A label only: nothing is charged or processed.</p>@include('books.partials.field-error', ['id' => 'x-method'])</div>
    <div class="field"><label for="x-amount">Amount</label><input class="amount-in" id="x-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $problems->attributesWithHelp('x-amount') !!}><p class="help" id="x-amount-help">Leave it empty if it changes: the expense form then asks for it.</p>@include('books.partials.field-error', ['id' => 'x-amount'])</div>
    <div class="field span-2"><label for="x-memo">Memo</label><textarea id="x-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('x-memo') !!}>{{ $form->memo }}</textarea>@include('books.partials.field-error', ['id' => 'x-memo'])</div>
</div>
<h2 class="field-label">Where it goes</h2>
@include('expenses.partials.lines', ['caption' => 'The expense\'s lines: where the money went'])
@include('expenses.partials.placed', ['amount' => 'Payment', 'button' => $save])
