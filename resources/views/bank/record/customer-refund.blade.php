{{--
    A customer's credit paid back.
      form, contact, credit, customers  App\Http\Banking\RefundRecord::data()
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
<div class="doc-head">
    @include('bank.record.fixed', ['id' => 'r-date', 'label' => 'Date', 'money' => 'r-account'])
    <div class="field span-2"><label for="r-customer">Customer</label><select id="r-customer" name="customer" {!! $problems->attributes('r-customer') !!}>
        <option value="">Choose a customer</option>
        @foreach ($customers as [$id, $label])
            <option value="{{ $id }}" @selected((string) $id === $form['customer'])>{{ $label }}</option>
        @endforeach
    </select>@include('books.partials.field-error', ['id' => 'r-customer'])</div>
    @include('bank.record.method', ['ids' => ['r-method', 'r-ref'], 'given' => [$form['method'], $form['reference']], 'methods' => Settling::METHODS, 'none' => false])
    @include('bank.record.memo', ['id' => 'r-memo', 'memo' => $form['memo']])
</div>
@if ($credit === null)
    <div class="panel-inset"><p>Choose the customer, then Show the credit: what they hold on the date is shown here.</p></div>
@else
    <dl class="figure-rows doc-totals">
        <div><dt>Credit held on <time datetime="{{ $form['date'] }}">{{ Figures::words($form['date']) }}</time></dt><dd>{{ Settling::plain($credit) }}</dd></div>
        <div><dt>This refund</dt><dd>{{ Settling::plain($record->amount()) }}</dd></div>
        <div class="total-fig"><dt>Credit left</dt><dd>{{ Settling::plain($credit - $record->amount()) }}</dd></div>
    </dl>
@endif
<div class="lines-actions"><button type="submit" class="button secondary small" name="action" value="totals">Show the credit</button></div>
<p class="help">A check of the customer's that came back is not a refund. For that, choose <a href="{{ route('bank.returned', $line) }}">The bank returned this payment</a>.</p>
