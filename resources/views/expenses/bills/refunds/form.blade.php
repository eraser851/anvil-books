@extends('anvil-ui::layouts.app')

{{--
    Record a credit refunded (CreditRefundsController@create and @store; mockups/books-0.11, BM301
    credit-refund-form).
      form           App\Http\Bills\CreditRefundForm: what is drawn in the fields
      problems       App\Http\Books\Problems
      contact        the vendor, or null: then it is chosen here
      held           what it holds on the date, the oldest first: source, left; credit: their sum
      accounts       groups of the accounts it may come into
      vendors        list of [id, name]
      startDate      the start date for bills, or null
      closedThrough  the lock date, or null
--}}

@use('App\Bills\BillSettlements')
@use('App\Http\Bills\BillLinks')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseChoices')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php($dated = Dates::isDate($form->date))

@section('title', 'Record a credit refunded')
@section('eyebrow', 'Bills')
@section('heading', 'Record a credit refunded')

@section('content')
    @if ($contact !== null && $dated && $credit === 0 && ! $problems->any())
        <section class="panel empty-state" aria-label="No credit to refund">
            <p><strong>No credit to refund</strong></p>
            <p>{{ $contact->name }} holds nothing of yours on {{ Figures::words($form->date) }}. Money back for something you paid as an expense is a <a href="{{ route('expenses.refunds.create') }}">vendor refund</a>.</p>
            <div class="cluster"><a class="button secondary" href="{{ route('expenses.vendors.show', $contact) }}">Back to the vendor</a></div>
        </section>
    @else
        <p class="page-lead">Money a vendor paid back to you out of a credit you held with them.</p>
        <div class="stack-lg">
            @include('books.partials.problems', ['title' => 'The refund wasn\'t recorded.'])
            @include('expenses.bills.start-note')
            @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Refunds dated after it can be recorded.'])

            <form method="post" action="{{ route('expenses.bills.refunds.store') }}" class="panel" novalidate aria-label="Credit refunded">
                @csrf
                {{-- Enter in a field draws the form again: the first button of a form is the one Enter presses. --}}
                <button type="submit" name="action" value="update" hidden tabindex="-1">Update</button>
                <input type="hidden" name="key" value="{{ $form->key }}">
                @if ($contact !== null)
                    <input type="hidden" name="vendor" value="{{ $contact->id }}">
                    @if ($dated)
                        <dl class="figure-rows">
                            @foreach ($held as $of)
                                @php($from = BillSettlements::dateOf($of['source']))
                                <div><dt>From <a class="entry-no" href="{{ BillLinks::to($of['source']) }}">{{ $of['source']->label() }}</a>, <time datetime="{{ $from }}">{{ Figures::short($from) }}</time></dt><dd>{{ Settling::plain($of['left']) }}</dd></div>
                            @endforeach
                            <div class="total-fig"><dt>{{ $contact->name }}'s credit on <time datetime="{{ $form->date }}">{{ Figures::words($form->date) }}</time></dt><dd>{{ Settling::plain($credit) }}</dd></div>
                        </dl>
                    @else
                        <p>From {{ $contact->name }}.</p>
                    @endif
                @endif
                <div class="doc-head">
                    @if ($contact === null)
                        <div class="field span-2"><label for="f-vendor">Vendor</label><select id="f-vendor" name="vendor" {!! $problems->attributesWithHelp('f-vendor') !!}>
                            <option value="">Choose a vendor</option>
                            @foreach ($vendors as [$id, $label])
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </select><p class="help" id="f-vendor-help">Choose it, then Update: what it holds of yours is shown here.</p>@include('books.partials.field-error', ['id' => 'f-vendor'])</div>
                    @endif
                    <div class="field"><label for="f-date">Date received</label><input type="date" id="f-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('f-date') !!}>@include('books.partials.field-error', ['id' => 'f-date'])</div>
                    <div class="field"><label for="f-amount">Amount</label><input class="amount-in" id="f-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $contact === null ? $problems->attributes('f-amount') : $problems->attributesWithHelp('f-amount') !!}>@if ($contact !== null)<p class="help" id="f-amount-help">Up to {{ Settling::words($credit) }}.</p>@endif @include('books.partials.field-error', ['id' => 'f-amount'])</div>
                    <div class="field"><label for="f-account">Received into</label><select id="f-account" name="account" {!! $problems->attributes('f-account') !!}>
                        <option value="">Choose an account</option>
                        @include('expenses.partials.options', ['groups' => $accounts, 'chosen' => $form->account])
                    </select>@include('books.partials.field-error', ['id' => 'f-account'])</div>
                    <div class="field"><label for="f-method">Method</label><select id="f-method" name="method" {!! $problems->attributesWithHelp('f-method') !!}>
                        <option value="">Not given</option>
                        @foreach (ExpenseChoices::methods() as $value => $label)
                            <option value="{{ $value }}" @selected($value === $form->method)>{{ $label }}</option>
                        @endforeach
                    </select><p class="help" id="f-method-help">A label only: nothing is charged or processed.</p>@include('books.partials.field-error', ['id' => 'f-method'])</div>
                    <div class="field"><label for="f-ref">Reference</label><input id="f-ref" name="reference" autocomplete="off" maxlength="100" value="{{ $form->reference }}" {!! $problems->attributes('f-ref') !!}>@include('books.partials.field-error', ['id' => 'f-ref'])</div>
                    <div class="field"><label for="f-memo">Memo</label><input id="f-memo" name="memo" autocomplete="off" maxlength="500" value="{{ $form->memo }}" {!! $problems->attributes('f-memo') !!}>@include('books.partials.field-error', ['id' => 'f-memo'])</div>
                </div>
                <div class="cluster form-actions">
                    <button type="submit" class="button primary" name="action" value="record">Record the refund</button>
                    <button type="submit" class="button secondary" name="action" value="update">Update</button>
                    <a class="button secondary" href="{{ $contact === null ? route('expenses.bills') : route('expenses.vendors.show', $contact) }}">Cancel</a>
                </div>
                <p class="help">Next, one question says what will be recorded, before anything is.</p>
            </form>
        </div>
    @endif
@endsection
