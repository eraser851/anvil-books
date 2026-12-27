{{--
    What a vendor paid back of a credit.
      form, contact, held, credit, vendors, methods  App\Http\Banking\VendorCreditRefundRecord::data()
--}}
@use('App\Bills\BillSettlements')
@use('App\Http\Bills\BillLinks')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
<div class="doc-head">
    @include('bank.record.fixed', ['id' => 'f-date', 'label' => 'Date received', 'money' => 'f-account'])
    <div class="field span-2"><label for="f-vendor">Vendor</label><select id="f-vendor" name="vendor" {!! $problems->attributes('f-vendor') !!}>
        <option value="">Choose a vendor</option>
        @foreach ($vendors as [$id, $label])
            <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
        @endforeach
    </select>@include('books.partials.field-error', ['id' => 'f-vendor'])</div>
    @include('bank.record.method', ['ids' => ['f-method', 'f-ref'], 'given' => [$form->method, $form->reference], 'none' => true])
    @include('bank.record.memo', ['id' => 'f-memo', 'memo' => $form->memo])
</div>
@if ($credit === null)
    <div class="panel-inset"><p>Choose the vendor, then Show the credit: what it holds of yours on the date is shown here.</p></div>
@else
    <dl class="figure-rows doc-totals">
        @foreach ($held as $of)
            @php($from = BillSettlements::dateOf($of['source']))
            <div><dt>From <a class="entry-no" href="{{ BillLinks::to($of['source']) }}">{{ $of['source']->label() }}</a>, <time datetime="{{ $from }}">{{ Figures::short($from) }}</time></dt><dd>{{ Settling::plain($of['left']) }}</dd></div>
        @endforeach
        <div><dt>Credit held on <time datetime="{{ $form->date }}">{{ Figures::words($form->date) }}</time></dt><dd>{{ Settling::plain($credit) }}</dd></div>
        <div><dt>This refund</dt><dd>{{ Settling::plain($record->amount()) }}</dd></div>
        <div class="total-fig"><dt>Credit left</dt><dd>{{ Settling::plain($credit - $record->amount()) }}</dd></div>
    </dl>
@endif
<div class="lines-actions"><button type="submit" class="button secondary small" name="action" value="totals">Show the credit</button></div>
<p class="help">Money a vendor paid back for something bought as an expense is a <a href="{{ route('bank.record', [$line, 'vendor_refund']) }}">vendor refund</a>.</p>
