@extends('anvil-ui::layouts.app')

{{--
    Expenses before the first one (ExpensesController@index; mockups/books-0.8, BM129,
    expenses-empty).
      payables    the accounts payable account, or null
      billsStart  the start date for bills, or null: from it a bill is paid as a bill, not by an expense
--}}

@use('App\Http\Expenses\ExpenseWords')
@use('App\Support\BooksIcons')

@section('title', 'Expenses')
@section('heading', 'Expenses')

@section('content')
    @include('expenses.partials.tabs', ['current' => 'expenses'])
    <div class="stack-lg">
        @include('recurring.partials.due-line', ['kind' => 'expense'])
        <section class="panel empty-state" aria-label="No expenses yet">
            {{ BooksIcons::svg('expenses') }}
            <p><strong>No expenses yet</strong></p>
            <p>Record each payment out of a bank or card account: the vendor, the account it belongs to, and what it was for. One payment can be split across several accounts to the cent. Paying the card from the bank is a transfer, not an expense.</p>
            @can('record-expenses')
                <div class="cluster"><a class="button primary" href="{{ route('expenses.create') }}">New expense</a></div>
            @endcan
        </section>
        <p class="sign-rule">Spending before you started here is in your opening balances.@if ($billsStart !== null) A bill still unpaid from then is <a href="{{ route('expenses.bills') }}">a bill</a>, carried in under Settings, Bills.@else A bill still unpaid from then is on {{ $payables === null ? 'accounts payable' : ExpenseWords::account($payables) }} for its vendor: when you pay it, put a line of the expense on {{ $payables === null ? 'that account' : $payables->code }} and name the vendor.@endif</p>
    </div>
@endsection
