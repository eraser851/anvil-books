{{--
    Sales tax paid over: the tax collected, and anything else on lines of its own.
      form, totals, payable, holds, chart, lineAccounts, vendors, methods  App\Http\Banking\ExpenseRecord::data()
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@php(['tax_from' => $from, 'tax_to' => $to, 'tax_paid_over' => $over] = $form->more)
<div class="doc-head">
    @include('bank.record.fixed', ['id' => 'x-date', 'label' => 'Date paid', 'money' => 'x-money'])
    @include('bank.record.vendor', ['label' => 'Paid to', 'none' => 'Choose the tax agency', 'help' => 'The tax agency, a vendor; required.'])
    @include('bank.record.method', ['ids' => ['x-method', 'x-ref'], 'given' => [$form->method, $form->reference], 'none' => true])
    <div class="field"><label for="x-tax-from">Covers, from</label><input type="date" id="x-tax-from" name="tax_from" value="{{ $from }}" {!! $problems->attributes('x-tax-from') !!}>@include('books.partials.field-error', ['id' => 'x-tax-from'])</div>
    <div class="field"><label for="x-tax-to">Covers, to</label><input type="date" id="x-tax-to" name="tax_to" value="{{ $to }}"></div>
    @include('bank.record.memo', ['id' => 'x-memo', 'memo' => $form->memo])
</div>
<div class="tax-parts">
    <div class="field"><label for="x-over">Tax collected, paid over</label><input class="amount-in" id="x-over" name="tax_paid_over" inputmode="decimal" autocomplete="off" value="{{ $over }}" {!! $problems->attributesWithHelp('x-over') !!}><p class="help" id="x-over-help">@if ($payable === null)No account in the chart holds the sales tax payable role, so there is no tax to pay over here.@else{{ 'Lowers '.ExpenseWords::account($payable).($holds === null ? '.' : ', which holds '.Settling::words($holds).' on '.Figures::words($form->date).'.') }}@endif</p>@include('books.partials.field-error', ['id' => 'x-over'])</div>
</div>
<h2 class="field-label">Other lines: tax you did not collect, a penalty, interest</h2>
@include('expenses.partials.lines', ['caption' => 'The other lines: what else the payment covers'])
<dl class="figure-rows doc-totals">
    <div><dt>Tax collected, paid over</dt><dd>{{ Settling::plain($totals['over']) }}</dd></div>
    <div><dt>Other lines</dt><dd>{{ Settling::plain($totals['other']) }}</dd></div>
    <div class="total-fig"><dt>{{ $totals['total'] === $record->amount() ? 'Both parts, the same as the bank\'s line' : 'Both parts; the bank\'s line is '.Settling::plain($record->amount()) }}</dt><dd>{{ Settling::plain($totals['total']) }}</dd></div>
</dl>
