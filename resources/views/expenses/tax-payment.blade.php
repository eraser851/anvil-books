@extends('anvil-ui::layouts.app')

{{--
    Sales tax, Record a payment (TaxPaymentsController; mockups/books-0.8, BM173 and BM174).
      form           App\Http\Expenses\ExpenseForm: what is drawn in the fields
      totals         over, other, total: the payment's parts, in cents
      problems       App\Http\Books\Problems
      chart          every account, by id
      moneyAccounts  groups of the bank and card accounts
      lineAccounts   groups of the accounts a line may name
      vendors        list of [id, name]
      methods        method => words
      closedThrough  the lock date, or null
      payable        the account that holds the tax collected, or null
      net            the net tax charged in the dates it covers (cents), or null when they can't be read
      holds          what the account holds on the date paid (cents), or null
--}}

@use('App\Http\Books\Choices')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Invoicing\SalesTaxSummary')

@php
    ['tax_from' => $from, 'tax_to' => $to, 'tax_paid_over' => $over] = $form->more;
    $money = $chart->get((int) $form->money);
    $moneyOffered = array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $moneyAccounts)));
@endphp

@section('title', 'Record a payment')
@section('eyebrow', 'Sales tax')
@section('heading', 'Record a payment')

@section('content')
    <p class="page-lead">Money paid to the tax agency: the sales tax you collected, paid over, and any other tax, penalty or interest on lines of its own. It records money paid; it is not a return.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The payment wasn\'t recorded.'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Payments dated after it can be recorded.'])

        <form method="post" action="{{ route('sales.tax.payments.store') }}" class="panel" novalidate aria-label="Sales tax payment">
            @csrf
            {{-- Enter in a field updates the totals: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="key" value="{{ $form->key }}">

            <div class="doc-head">
                <div class="field span-2"><label for="x-vendor">Tax agency</label><select id="x-vendor" name="vendor" {!! $problems->attributesWithHelp('x-vendor') !!}>
                    <option value="">Choose the tax agency</option>
                    @foreach ($vendors as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="x-vendor-help">A vendor; required.</p>@include('books.partials.field-error', ['id' => 'x-vendor'])</div>
                <div class="field"><label for="x-date">Date paid</label><input type="date" id="x-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('x-date') !!}>@include('books.partials.field-error', ['id' => 'x-date'])</div>
                <div class="field"><label for="x-money">Paid from</label><select id="x-money" name="account" {!! $problems->attributes('x-money') !!}>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $moneyAccounts, 'chosen' => $form->money])
                    @if ($money !== null && ! in_array($form->money, $moneyOffered, true))
                        <optgroup label="As sent, not offered"><option value="{{ $money->id }}" selected>{{ Choices::accountLabel($money) }}</option></optgroup>
                    @endif
                </select>@include('books.partials.field-error', ['id' => 'x-money'])</div>
                <div class="field"><label for="x-method">Method</label><select id="x-method" name="method" {!! $problems->attributes('x-method') !!}>
                    <option value="">Not given</option>
                    @foreach ($methods as $method => $label)
                        <option value="{{ $method }}" @selected($method === $form->method)>{{ $label }}</option>
                    @endforeach
                </select>@include('books.partials.field-error', ['id' => 'x-method'])</div>
                <div class="field"><label for="x-ref">Reference</label><input id="x-ref" name="reference" maxlength="100" autocomplete="off" value="{{ $form->reference }}" {!! $problems->attributes('x-ref') !!}>@include('books.partials.field-error', ['id' => 'x-ref'])</div>
                <div class="field"><label for="x-tax-from">The period it covers, from</label><input type="date" id="x-tax-from" name="tax_from" value="{{ $from }}" {!! $problems->attributes('x-tax-from') !!}>@include('books.partials.field-error', ['id' => 'x-tax-from'])</div>
                <div class="field"><label for="x-tax-to">To<span class="visually-hidden">, the period it covers</span></label><input type="date" id="x-tax-to" name="tax_to" value="{{ $to }}"></div>
                <div class="field span-2"><label for="x-memo">Memo</label><textarea id="x-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('x-memo') !!}>{{ $form->memo }}</textarea>@include('books.partials.field-error', ['id' => 'x-memo'])</div>
            </div>

            @if ($net !== null)
                <div class="panel-inset"><p><time datetime="{{ $from }}">{{ Figures::words($from) }}</time> to <time datetime="{{ $to }}">{{ Figures::words($to) }}</time>: net tax charged <strong>{{ Settling::words($net) }}</strong>@if ($payable !== null && $holds !== null); {{ ExpenseWords::account($payable) }} on <time datetime="{{ $form->date }}">{{ Figures::words($form->date) }}</time>: <strong>{{ Settling::words($holds) }}</strong>@endif. <a href="{{ route('sales.tax', ['from' => $from, 'to' => $to]) }}">The summary for these dates</a></p></div>
            @endif

            <div class="tax-parts">
                <div class="field"><label for="x-over">Tax collected, paid over</label><input class="amount-in" id="x-over" name="tax_paid_over" inputmode="decimal" autocomplete="off" value="{{ $over }}" {!! $problems->attributesWithHelp('x-over') !!}><p class="help" id="x-over-help">@if ($payable === null)No account in the chart holds the sales tax payable role, so there is no tax to pay over here.@else{{ 'Lowers '.ExpenseWords::account($payable).'. At most what it holds on the date paid.' }}@endif</p>@include('books.partials.field-error', ['id' => 'x-over'])</div>
            </div>

            <h2 class="field-label">Other lines: tax you did not collect, a penalty, interest</h2>
            @include('expenses.partials.lines', ['caption' => 'The other lines: what else the payment covers'])
            <dl class="figure-rows doc-totals">
                <div><dt>Tax collected, paid over</dt><dd>{{ Settling::plain($totals['over']) }}</dd></div>
                <div><dt>Other lines</dt><dd>{{ Settling::plain($totals['other']) }}</dd></div>
                <div class="total-fig"><dt>Payment{{ $money === null ? '' : ' out of '.ExpenseWords::account($money) }}</dt><dd>{{ Settling::plain($totals['total']) }}</dd></div>
            </dl>
            <p class="server-note">Worked out by Anvil Books when you choose Update totals or Record the payment, never by the browser.</p>

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record the payment</button>
                <a class="button secondary" href="{{ route('sales.tax') }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is. A receipt can be added on its page once it is recorded.</p>
        </form>

        <section class="panel" aria-labelledby="x-not">
            <div class="panel-heading"><div><p class="eyebrow">What Anvil Books does not do</p><h2 id="x-not">About sales tax</h2></div></div>
            <div class="stack-sm">
                <p>{{ SalesTaxSummary::WHAT_ANVIL_DOES }}</p>
                <p>{{ SalesTaxSummary::WHAT_ANVIL_DOES_NOT_DO }}</p>
            </div>
        </section>
    </div>
@endsection
