@extends('anvil-ui::layouts.app')

{{--
    Record a bill payment (BillPaymentsController@create and @store; mockups/books-0.11: BM289
    bill-payment-form, BM290 bill-payment-over), and the copy "Void and copy" opens.
      form           App\Http\Bills\PaymentForm: what is drawn in the fields
      problems       App\Http\Books\Problems
      contact        the vendor chosen, or null
      open           the vendor's open bills on the date, the oldest due first: bill, owed
      vendors        list of [id, name]
      accounts       groups of the accounts it may be paid from
      referenceHelp  what the check number's field says, or null
      startDate      the start date for bills, or null
      closedThrough  the lock date, or null
      copied         the voided payment this one corrects (App\Http\Bills\BillPages::copied()), or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseChoices')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $amount = $form->minor();
    $left = $form->left();
@endphp

@section('title', 'Record a bill payment')
@section('eyebrow', 'Bills')
@section('heading', 'Record a bill payment')

@section('content')
    <p class="page-lead">Money you paid to one vendor. It can pay several bills at once, part of one, or more than is owed.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The payment wasn\'t recorded.'])
        @include('expenses.bills.start-note')
        @include('expenses.bills.partials.copied', ['noun' => 'payment', 'page' => 'expenses.bills.payments.show'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Payments dated after it can be recorded.'])

        <form method="post" action="{{ route('expenses.bills.payments.store') }}" class="panel" novalidate aria-label="Bill payment">
            @csrf
            {{-- Enter in a field draws the form again with its sums: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="update" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="key" value="{{ $form->key }}">
            @foreach ($form->hiddenBeside() as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <div class="doc-head">
                <div class="field span-2"><label for="p-vendor">Vendor</label><select id="p-vendor" name="vendor" {!! $problems->attributes('p-vendor') !!}>
                    <option value="">Choose a vendor</option>
                    @foreach ($vendors as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
                    @endforeach
                </select>@include('books.partials.field-error', ['id' => 'p-vendor'])</div>
                <div class="field"><label for="p-date">Date paid</label><input type="date" id="p-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('p-date') !!}>@include('books.partials.field-error', ['id' => 'p-date'])</div>
                <div class="field"><label for="p-amount">Amount</label><input class="amount-in" id="p-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $problems->attributes('p-amount') !!}>@include('books.partials.field-error', ['id' => 'p-amount'])</div>
                <div class="field"><label for="p-account">Paid from</label><select id="p-account" name="account" {!! $problems->attributesWithHelp('p-account') !!}>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $accounts, 'chosen' => $form->account])
                </select><p class="help" id="p-account-help">A bank account or a card.</p>@include('books.partials.field-error', ['id' => 'p-account'])</div>
                <div class="field"><label for="p-method">Method</label><select id="p-method" name="method" {!! $problems->attributesWithHelp('p-method') !!}>
                    <option value="">Not given</option>
                    @foreach (ExpenseChoices::methods() as $value => $label)
                        <option value="{{ $value }}" @selected($value === $form->method)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="p-method-help">A label only: nothing is charged or processed.</p>@include('books.partials.field-error', ['id' => 'p-method'])</div>
                <div class="field"><label for="p-ref">{{ $form->method === 'check' ? 'Check number' : 'Reference' }}</label><input id="p-ref" name="reference" autocomplete="off" maxlength="100" value="{{ $form->reference }}" {!! $referenceHelp === null ? $problems->attributes('p-ref') : $problems->attributesWithHelp('p-ref') !!}>@if ($referenceHelp !== null)<p class="help" id="p-ref-help">{{ $referenceHelp }}</p>@endif @include('books.partials.field-error', ['id' => 'p-ref'])</div>
                <div class="field"><label for="p-memo">Memo</label><input id="p-memo" name="memo" autocomplete="off" maxlength="500" value="{{ $form->memo }}" {!! $problems->attributes('p-memo') !!}>@include('books.partials.field-error', ['id' => 'p-memo'])</div>
            </div>

            @if ($contact === null)
                <div class="panel-inset"><p>Choose the vendor, then Update totals: its open bills are listed here, the oldest due first.</p></div>
            @elseif (! Dates::isDate($form->date))
                @foreach ($form->rows as $id => $typed)
                    <input type="hidden" name="apply[{{ $id }}]" value="{{ $typed }}">
                @endforeach
                <div class="panel-inset"><p>Give the date, then Update totals: the bills owed on it are listed here, with the amounts as typed.</p></div>
            @elseif ($open === [])
                <div class="panel-inset"><p><strong>No open bill: the payment will be kept as a credit.</strong> {{ $contact->name }} is owed nothing on {{ Figures::words($form->date) }}. What you pay in advance is held by the vendor; it can pay a later bill, or be paid back to you.</p></div>
            @else
                <h2 class="field-label">Open bills, the oldest due first</h2>
                @include('expenses.bills.partials.open-bills', ['rows' => $form->rows, 'caption' => "{$contact->name}'s open bills and what this payment applies to each"])
                <p class="help">{{ $copied === null ? 'Filled from the oldest due first' : "As they were on {$copied['label']}" }}; change any amount, then Update totals.</p>
            @endif

            <dl class="figure-rows doc-totals">
                <div><dt>Payment</dt><dd>{{ $amount === null ? '—' : Settling::plain($amount) }}</dd></div>
                <div><dt>Applied to bills</dt><dd>{{ Settling::plain($form->applied()) }}</dd></div>
                <div class="total-fig"><dt>Left over</dt><dd>{{ $left === null ? '—' : Settling::plain($left) }}</dd></div>
            </dl>

            @if ($left !== null && $left > 0)
                <div @class(['keep-credit', 'bad' => $problems->field('p-keep') !== null])>
                    <label class="choice"><input type="checkbox" id="p-keep" name="keep" value="1" @checked($form->keeps()) {!! $problems->attributes('p-keep') !!}> Keep the rest, {{ Settling::words($left) }}, as a credit with {{ $contact === null ? 'the vendor' : $contact->name }}</label>
                    @if ($problems->field('p-keep') !== null)
                        @include('books.partials.field-error', ['id' => 'p-keep'])
                    @else
                        <p class="help">The rest of the payment, kept with the vendor to pay a later bill or to be refunded.</p>
                    @endif
                </div>
            @endif

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record the payment</button>
                <button type="submit" class="button secondary" name="action" value="update">Update totals</button>
                <a class="button secondary" href="{{ $copied !== null ? route('expenses.bills.payments.show', $copied['id']) : route('expenses.bills') }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.</p>
        </form>
    </div>
@endsection
