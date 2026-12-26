@extends('anvil-ui::layouts.app')

{{--
    Sales › Customers (CustomersController@index; mockups/books-0.7, customers).
      customers    the contacts marked customers, by name
      figures      contact id => owed, overdue, credit (cents), oldest (the oldest due date open, or null)
      today        the date the figures are on
      receivables  the receivables account, or null
      startDate    the invoicing start date, or null
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')

@php
    $plain = static fn (int $minor): string => Money::ofMinor($minor)->plain();
    $totals = ['owed' => array_sum(array_column($figures, 'owed')), 'overdue' => array_sum(array_column($figures, 'overdue')), 'credit' => array_sum(array_column($figures, 'credit'))];
@endphp

@section('title', 'Customers')
@section('heading', 'Sales')
@section('actions')
    @if (auth()->user()?->can('manage-sales') && auth()->user()?->can('manage-contacts'))
        <a class="button primary" href="{{ route('sales.customers.create') }}">Add a customer</a>
    @endif
@endsection

@section('content')
    <p class="page-lead">Your customers, with what each owes on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>. A customer is a contact marked as one; the same record is under Contacts.</p>
    @include('invoicing.partials.tabs', ['current' => 'sales.customers'])
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        <section class="panel" aria-labelledby="cu-list">
            <div class="panel-heading"><div><h2 id="cu-list">{{ Figures::count($customers->count(), 'customer', 'customers') }}</h2></div></div>
            <table class="amount-table rtable">
                <caption class="visually-hidden">Customers and what each owes</caption>
                <thead><tr><th scope="col">Customer</th><th scope="col" class="num">Owed</th><th scope="col" class="num">Overdue</th><th scope="col" class="num">Credit</th><th scope="col">Oldest due</th></tr></thead>
                <tbody>
                    @foreach ($customers as $customer)
                        @php($row = $figures[$customer->id])
                        <tr>
                            <td class="lead"><a href="{{ route('sales.customer', $customer) }}">{{ $customer->name }}</a>@if ($customer->tax_exempt) <span class="chip accent">Tax-exempt</span>@endif @if ($customer->retired_at !== null)<span class="chip warn">Retired</span>@endif</td>
                            <td class="num main-amount" data-label="Owed">{{ $plain($row['owed']) }}</td>
                            <td class="num" data-label="Overdue">{{ $plain($row['overdue']) }}</td>
                            <td class="num" data-label="Credit">{{ $plain($row['credit']) }}</td>
                            <td data-label="Oldest due">@if ($row['oldest'] !== null)<time datetime="{{ $row['oldest'] }}">{{ Figures::short($row['oldest']) }}</time>@else<span class="muted-cell">Nothing open</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="total-row"><td class="full">Totals</td><td class="num main-amount" data-label="Owed">{{ $plain($totals['owed']) }}</td><td class="num" data-label="Overdue">{{ $plain($totals['overdue']) }}</td><td class="num" data-label="Credit">{{ $plain($totals['credit']) }}</td><td class="hide-phone"></td></tr></tfoot>
            </table>
            <p class="sign-rule">"Owed" is what is open on a customer's invoices; "Credit" is what they paid in and have not used.@if ($receivables !== null) Each customer's owed less credit is their line of {{ $receivables->code }} {{ $receivables->name }}.@endif</p>
        </section>
    </div>
@endsection
