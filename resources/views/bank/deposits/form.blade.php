@extends('anvil-ui::layouts.app')

{{--
    New deposit (DepositsController@create and @store; mockups/books-0.9: deposit-form, deposit-fee and
    deposit-no-payments).
      form      App\Http\Expenses\ExpenseForm: the date, the account, the memo and the other lines, as typed
      payments  the ids of the payments ticked
      waiting   App\Banking\UndepositedFunds::waiting()
      funds     the undeposited funds account, or null
      totals    payments, other, total: what the form comes to
      accounts  groups of the accounts it can go into
      chart, lineAccounts, problems, closedThrough
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@section('title', 'New deposit')
@section('eyebrow', 'Deposits')
@section('heading', 'New deposit')

@section('content')
    <p class="page-lead">What you paid in at the bank, as one amount on its statement.</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'The deposit wasn\'t recorded.'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'A deposit is dated after that.'])
        <form method="post" action="{{ route('bank.deposits.store') }}" class="panel" novalidate aria-label="New deposit">
            @csrf
            {{-- Enter in a field draws the form again with its sums: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="key" value="{{ $form->key }}">
            <div class="doc-head">
                <div class="field"><label for="d-date">Date</label><input type="date" id="d-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('d-date') !!}>@include('books.partials.field-error', ['id' => 'd-date'])</div>
                <div class="field"><label for="d-into">Into</label><select id="d-into" name="account" {!! $problems->attributes('d-into') !!}>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $accounts, 'chosen' => $form->money])
                </select>@include('books.partials.field-error', ['id' => 'd-into'])</div>
                <div class="field span-2"><label for="d-memo">Memo</label><textarea id="d-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('d-memo') !!}>{{ $form->memo }}</textarea>@include('books.partials.field-error', ['id' => 'd-memo'])</div>
            </div>
            <h2 class="field-label">Payments waiting in Undeposited funds</h2>
            @if ($waiting === [])
                <p class="help">None is waiting. A deposit needs no payments: interest and your own money come in this way.</p>
            @else
                <table class="amount-table rtable money-lines tick-table">
                    <caption class="visually-hidden">Payments in Undeposited funds, the oldest first</caption>
                    <thead><tr><th scope="col" class="c-tick">Pay in</th><th scope="col">Payment</th><th scope="col">Received</th><th scope="col">Method</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($waiting as $row)
                            @php
                                $payment = $row['payment'];
                                $received = Dates::plain((string) $payment->payment_date);
                            @endphp
                            <tr>
                                <td class="c-tick"><label class="choice"><input type="checkbox" name="payments[]" value="{{ $payment->id }}" @checked(in_array($payment->id, $payments, true))><span>Pay in<span class="visually-hidden">: Payment {{ $payment->id }}, {{ $row['customer'] }}, {{ Settling::plain($payment->amount_minor) }}</span></span></label></td>
                                <td class="lead">Payment {{ $payment->id }}<span class="m-sub">{{ $row['customer'] }}</span></td>
                                <td class="full" data-label="Received"><time datetime="{{ $received }}">{{ Figures::short($received) }}</time></td>
                                <td data-label="Method">{{ ucfirst(Settling::method((string) $payment->method, $payment->reference)) }}</td>
                                <td class="num main-amount" data-label="Amount">{{ Settling::plain($payment->amount_minor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full" colspan="4">Ticked</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($totals['payments']) }}</td></tr></tfoot>
                </table>
            @endif
            <h2 class="field-label">Anything else in it</h2>
            <p class="help">Interest, the owner's own money, or a fee the bank kept back, typed with a minus. Leave it empty when the payments are all there is.</p>
            @include('expenses.partials.lines', ['caption' => 'The other lines: what else the deposit holds'])
            <dl class="figure-rows doc-totals">
                <div><dt>Payments</dt><dd>{{ Settling::plain($totals['payments']) }}</dd></div>
                <div><dt>Other lines</dt><dd>{{ Settling::plain($totals['other']) }}</dd></div>
                <div class="total-fig"><dt>Deposit, as the bank will show it</dt><dd>{{ Settling::plain($totals['total']) }}</dd></div>
            </dl>
            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record the deposit</button>
                <a class="button secondary" href="{{ route('bank.deposits') }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.</p>
        </form>
    </div>
@endsection
