{{--
    An expense, or a vendor's refund, which is the same turned around.
      form, words, placed, chart, lineAccounts, vendors, methods, refundable  App\Http\Banking\ExpenseRecord::data()
--}}
@use('App\Http\Sales\Settling')
<input type="hidden" name="vendor_shown" value="{{ $form->vendorShown }}">
<input type="hidden" name="filled" value="{{ $form->filled }}">
<div class="doc-head">
    @include('bank.record.fixed', ['id' => 'x-date', 'label' => 'Date', 'money' => 'x-money'])
    @include('bank.record.vendor', ['label' => 'Vendor', 'none' => $words['no_vendor'], 'help' => $words['vendor_help']])
    @include('bank.record.method', ['ids' => ['x-method', 'x-ref'], 'given' => [$form->method, $form->reference], 'none' => true])
    @if ($refundable !== null)
        <div class="field span-2"><label for="x-refunds">The expense it refunds</label><select id="x-refunds" name="refunds" {!! $problems->attributesWithHelp('x-refunds') !!}>
            <option value="">None: a refund on its own</option>
            @foreach ($refundable as [$id, $label])
                <option value="{{ $id }}" @selected((string) $id === $form->more['refunds'])>{{ $label }}</option>
            @endforeach
        </select><p class="help" id="x-refunds-help">The vendor's expenses, not void. Choose the vendor, then Update totals, to list them.</p>@include('books.partials.field-error', ['id' => 'x-refunds'])</div>
    @endif
    @include('bank.record.memo', ['id' => 'x-memo', 'memo' => $form->memo])
</div>
<h2 class="field-label">{{ $words['lines'] }}</h2>
@include('expenses.partials.lines', ['caption' => $words['caption']])
<dl class="figure-rows doc-totals">
    <div><dt>Lines</dt><dd>{{ Settling::plain($placed['lines']) }}</dd></div>
    <div class="total-fig"><dt>Left to place, of the bank's {{ Settling::plain($record->amount()) }}</dt><dd>{{ Settling::plain((int) $placed['left']) }}</dd></div>
</dl>
