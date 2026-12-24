{{--
    A deposit: payments that waited in undeposited funds, and other money that came in with them, or alone.
      form, waiting, payments, funds, totals, chart, lineAccounts  App\Http\Banking\DepositRecord::data()
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
<div class="doc-head">
    @include('bank.record.fixed', ['id' => 'x-date', 'label' => 'Date', 'money' => 'x-money'])
    @include('bank.record.memo', ['id' => 'x-memo', 'memo' => $form->memo])
</div>
<fieldset>
    <legend class="field-label">Payments waiting in Undeposited funds</legend>
    @if ($waiting === [])
        <p class="help">None is waiting. A deposit needs no payments: interest and the owner's own money come in this way.</p>
    @else
        <ul class="pick-list">
            @foreach ($waiting as $row)
                @php
                    $payment = $row['payment'];
                    $received = Dates::plain((string) $payment->payment_date);
                @endphp
                <li><label class="choice"><input type="checkbox" name="payments[]" value="{{ $payment->id }}" @checked(in_array($payment->id, $payments, true))><span class="m-what"><strong>Payment {{ $payment->id }}</strong><span class="m-sub">{{ $row['customer'] }}, {{ Settling::method((string) $payment->method, $payment->reference) }}</span><span class="m-sub"><time datetime="{{ $received }}">{{ Figures::short($received) }}</time></span></span><span class="m-amt num">{{ Settling::plain($payment->amount_minor) }}</span></label></li>
            @endforeach
        </ul>
    @endif
</fieldset>
<h2 class="field-label">Other money in this deposit</h2>
<p class="help">Interest, the owner's money, or a minus for a fee the bank kept back. Leave it empty when the payments are all there is.</p>
@include('expenses.partials.lines', ['caption' => 'The other lines: what else the deposit holds'])
<dl class="figure-rows doc-totals">
    <div><dt>Payments</dt><dd>{{ Settling::plain($totals['payments']) }}</dd></div>
    <div><dt>Other lines</dt><dd>{{ Settling::plain($totals['other']) }}</dd></div>
    <div class="total-fig"><dt>{{ $totals['total'] === $record->amount() ? 'Deposit, the same as the bank\'s line' : 'Deposit; the bank\'s line is '.Settling::plain($record->amount()) }}</dt><dd>{{ Settling::plain($totals['total']) }}</dd></div>
</dl>
