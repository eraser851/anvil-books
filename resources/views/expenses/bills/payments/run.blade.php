@extends('anvil-ui::layouts.app')

{{--
    Record bill payments (BillPaymentRunsController@create and @store; mockups/books-0.11: BM285
    record-payments, BM317 on a phone).
      form           App\Http\Bills\RunForm: what is drawn in the fields
      problems       App\Http\Books\Problems
      open           the open bills on the date, by vendor, then the oldest due first: bill,
                     contact, owed, status, status_label (App\Bills\BillPaymentRuns::openBills())
      ticked, vendors, total  the bills ticked, their vendors, and what they are owed in all
      account, before  the account chosen and what it holds on the date, or null
      accounts       groups of the accounts they may be paid from
      startDate      the start date for bills, or null
      closedThrough  the lock date, or null
--}}

@use('App\Http\Bills\BillWords')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseChoices')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@section('title', 'Record bill payments')
@section('eyebrow', 'Bills')
@section('heading', 'Record bill payments')

@section('content')
    <p class="page-lead">Payments you have made or are making now, several vendors at once. Anvil Books pays nobody: you record here what you pay.</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'The payments weren\'t recorded.'])
        @include('expenses.bills.start-note')
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Payments dated after it can be recorded.'])

        <form method="post" action="{{ route('expenses.bills.payments.run.store') }}" class="panel" novalidate aria-label="Bill payments">
            @csrf
            {{-- Enter in a field draws the form again with its sums: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="update" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="key" value="{{ $form->key }}">
            <input type="hidden" name="checks_of" value="{{ $form->account }} {{ $form->method }}">
            @foreach ($form->changedChecks() as $vendor => $number)
                <input type="hidden" name="check[{{ $vendor }}]" value="{{ $number }}">
            @endforeach
            <div class="doc-head">
                <div class="field"><label for="r-date">Date</label><input type="date" id="r-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('r-date') !!}>@include('books.partials.field-error', ['id' => 'r-date'])</div>
                <div class="field"><label for="r-account">Paid from</label><select id="r-account" name="account" {!! $problems->attributesWithHelp('r-account') !!}>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $accounts, 'chosen' => $form->account])
                </select><p class="help" id="r-account-help">One account for all of them. A card can be chosen too.</p>@include('books.partials.field-error', ['id' => 'r-account'])</div>
                <div class="field"><label for="r-method">Method</label><select id="r-method" name="method" {!! $problems->attributesWithHelp('r-method') !!}>
                    <option value="">Not given</option>
                    @foreach (ExpenseChoices::methods() as $value => $label)
                        <option value="{{ $value }}" @selected($value === $form->method)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="r-method-help">A label only: nothing is charged or processed.</p>@include('books.partials.field-error', ['id' => 'r-method'])</div>
            </div>
            <h2 class="field-label">Open bills, by vendor</h2>
            @if (! Dates::isDate($form->date))
                @foreach ($form->ticked as $id)
                    <input type="hidden" name="pay[{{ $id }}]" value="1">
                @endforeach
            @endif
            @if ($open === [])
                <div class="panel-inset"><p>{{ Dates::isDate($form->date) ? 'No bill is owed on '.Figures::words($form->date).'.' : 'Give the date, then Update totals: the bills owed on it are listed here.' }}</p></div>
            @else
                @include('books.partials.field-error', ['id' => 'r-bills'])
                <table class="amount-table rtable money-lines tick-table">
                    <caption class="visually-hidden">Open bills on {{ Figures::words($form->date) }}, by vendor, then the oldest due first</caption>
                    <thead><tr><th scope="col" class="c-tick">Include</th><th scope="col">Bill</th><th scope="col">Vendor</th><th scope="col">Due</th><th scope="col">Status</th><th scope="col" class="num">Owed</th></tr></thead>
                    <tbody>
                        @foreach ($open as $row)
                            @php
                                $bill = $row['bill'];
                                $field = "r-bill-{$bill->id}";
                                $due = Dates::plain((string) $bill->due_date);
                                $describes = $problems->field($field) !== null ? $problems->attributes($field) : ($loop->first ? $problems->attributes('r-bills') : '');
                            @endphp
                            <tr><td class="c-tick"><label class="choice"><input type="checkbox" id="{{ $field }}" name="pay[{{ $bill->id }}]" value="1" @checked(in_array($bill->id, $form->ticked, true)) {!! $describes !!}><span>Include<span class="visually-hidden">: {{ $bill->label() }}, {{ $row['contact']->name }}, {{ Settling::plain($row['owed']) }}</span></span></label></td><td class="lead"><a class="entry-no" href="{{ route('expenses.bills.show', $bill) }}">{{ $bill->label() }}</a>@if ($bill->number !== null) <span class="doc-ref">{{ $bill->number }}</span>@endif @if ($bill->isCarriedIn()) <span class="chip">Carried in</span>@endif @include('books.partials.field-error', ['id' => $field])</td><td class="full" data-label="Vendor">{{ $row['contact']->name }}</td><td data-label="Due"><time datetime="{{ $due }}">{{ Figures::short($due) }}</time></td><td data-label="Status"><span class="chip {{ BillWords::CHIPS[$row['status']] }}">{{ $row['status_label'] }}</span></td><td class="num main-amount" data-label="Owed">{{ Settling::plain($row['owed']) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full" colspan="5">Ticked: {{ Figures::count($ticked, 'bill', 'bills') }}, {{ Figures::count($vendors, 'vendor', 'vendors') }}</td><td class="num main-amount" data-label="Owed">{{ Settling::plain($total) }}</td></tr></tfoot>
                </table>
            @endif
            <p class="help">A ticked bill is paid in full. For part of a bill, or to keep a rest as credit, <a href="{{ route('expenses.bills.payments.create') }}">record one payment</a> instead.</p>
            @if ($account !== null)
                @include('expenses.bills.payments.run-balance', ['date' => $form->date, 'after' => $before - $total])
            @endif

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record the payments</button>
                <button type="submit" class="button secondary" name="action" value="update">Update totals</button>
                <a class="button secondary" href="{{ route('expenses.bills') }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is. Check numbers are shown there and can be changed.</p>
        </form>
    </div>
@endsection
