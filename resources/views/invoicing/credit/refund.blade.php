@extends('anvil-ui::layouts.app')

{{--
    Refund credit (CreditController; mockups/books-0.7: refund, refund-over). What it posts is
    shown on the question that follows (invoicing.settle.confirm).
      form          customer, date, amount, method, reference, account, memo, key: as typed
      problems      App\Http\Books\Problems
      contact       the customer, or null
      date          the date of the figures; credit: the credit on it, in cents
      credits       label, date, left, url: each credit with something left, oldest first
      customers, accounts   lists of [id, label]
      closedThrough the lock date, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@section('title', 'Refund credit')
@section('eyebrow', $contact?->name ?? 'Sales')
@section('heading', 'Refund credit')

@section('content')
    @if ($contact !== null && $credit <= 0 && ! $problems->any())
        <section class="panel empty-state" aria-label="No credit to refund">
            <p><strong>No credit to refund</strong></p>
            <p>{{ $contact->name }} has no credit on {{ Figures::words($date) }}. A refund pays back credit only: a payment kept as credit, a void that released a payment, or a credit note larger than what was owed.</p>
            <div class="cluster"><a class="button secondary" href="{{ route('sales.customer', $contact) }}">Back to the customer</a></div>
        </section>
    @else
        <p class="page-lead">A <span class="term">refund</span> pays money back to a customer out of their credit. It can't refund what is not credit.</p>
        <div class="stack-lg">
            @include('books.partials.problems', ['title' => 'The refund wasn\'t recorded.'])
            @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Refunds dated after it can be recorded.'])

            <form method="post" action="{{ route('sales.refunds.store') }}" class="panel" novalidate aria-label="Refund">
                @csrf
                <button type="submit" name="step" value="check" hidden tabindex="-1">Record the refund</button>
                <input type="hidden" name="key" value="{{ $form['key'] }}">
                @if ($contact !== null)
                    <dl class="figure-rows">
                        @foreach ($credits as $source)
                            <div><dt>From <a href="{{ $source['url'] }}">{{ $source['label'] }}</a>, <time datetime="{{ $source['date'] }}">{{ Figures::short($source['date']) }}</time></dt><dd>{{ Settling::plain($source['left']) }}</dd></div>
                        @endforeach
                        <div class="total-fig"><dt>Credit on <time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dt><dd>{{ Settling::plain($credit) }}</dd></div>
                    </dl>
                @endif
                <div class="doc-head">
                    <div class="field span-2"><label for="r-customer">Customer</label><select id="r-customer" name="customer" {!! $problems->attributes('r-customer') !!}>
                        <option value="">Choose a customer</option>
                        @foreach ($customers as [$id, $label])
                            <option value="{{ $id }}" @selected((string) $id === $form['customer'])>{{ $label }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => 'r-customer'])</div>
                    <div class="field"><label for="r-date">Date</label><input type="date" id="r-date" name="date" value="{{ $form['date'] }}" {!! $problems->attributes('r-date') !!}>@include('books.partials.field-error', ['id' => 'r-date'])</div>
                    <div class="field"><label for="r-amount">Amount</label><input class="amount-in" id="r-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form['amount'] }}" {!! $problems->attributes('r-amount') !!}>@include('books.partials.field-error', ['id' => 'r-amount'])</div>
                    <div class="field"><label for="r-method">Method</label><select id="r-method" name="method" {!! $problems->attributes('r-method') !!}>
                        @foreach (Settling::METHODS as $value => $label)
                            <option value="{{ $value }}" @selected($value === $form['method'])>{{ $label }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => 'r-method'])</div>
                    <div class="field"><label for="r-ref">Reference</label><input id="r-ref" name="reference" value="{{ $form['reference'] }}" maxlength="100" {!! $problems->attributes('r-ref') !!}>@include('books.partials.field-error', ['id' => 'r-ref'])</div>
                    <div class="field"><label for="r-account">Paid from</label><select id="r-account" name="account" {!! $problems->attributes('r-account') !!}>
                        <option value="">Choose an account</option>
                        @foreach ($accounts as [$id, $label])
                            <option value="{{ $id }}" @selected((string) $id === $form['account'])>{{ $label }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => 'r-account'])</div>
                    <div class="field"><label for="r-memo">Memo</label><input id="r-memo" name="memo" value="{{ $form['memo'] }}" maxlength="500" {!! $problems->attributes('r-memo') !!}>@include('books.partials.field-error', ['id' => 'r-memo'])</div>
                </div>
                <div class="cluster form-actions">
                    <button type="submit" class="button primary" name="step" value="check">Record the refund</button>
                    <button type="submit" class="button secondary" name="step" value="update">Show the credit</button>
                    <a class="button secondary" href="{{ $contact === null ? route('sales') : route('sales.customer', $contact) }}">Cancel</a>
                </div>
                <p class="help">Next, one question says what will be recorded and what it posts, before anything is.</p>
            </form>
        </div>
    @endif
@endsection
