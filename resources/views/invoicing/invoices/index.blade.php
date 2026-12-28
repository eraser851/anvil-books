@extends('anvil-ui::layouts.app')

{{--
    Sales: the invoices, newest first (InvoicesController@index; mockups/books-0.7, invoices
    and invoices-void-shown).
      rows       each invoice or draft: id, draft (1 for a draft), invoice_id, number, carried_in,
                 contact_id, issue_date, due_date, total_minor (null: not worked out),
                 open_minor, status, status_label
      names      contact id => name
      today      the date the balances are on
      filters    status, customer, from, to, void
      customers  the customers for the filter
      openTotal  what is open on the rows shown, in cents
      startDate  the invoicing start date, or null
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')
@use('App\Http\Controllers\Sales\InvoicesController')

@php
    $chips = ['draft' => 'chip', 'open' => 'chip accent', 'part_paid' => 'chip accent', 'overdue' => 'chip warn', 'paid' => 'chip ok', 'written_off' => 'chip off', 'void' => 'chip off'];
    $money = static fn (int $minor): string => ($minor < 0 ? Money::MINUS : '').Money::ofMinor($minor)->plain();
@endphp

@section('title', 'Sales')
@section('heading', 'Sales')
@section('actions')
    @can('manage-sales')
        <a class="button secondary" href="{{ route('sales.payments.create') }}">Record a payment</a>
        <a class="button primary" href="{{ route('sales.drafts.create') }}">New invoice</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">Invoices from the newest. An <span class="term">open balance</span> is what is still owed on an invoice: its total less what has been paid, credited or written off. Balances on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    @include('invoicing.partials.tabs', ['current' => 'sales'])
    <div class="stack-lg">
        @include('recurring.partials.due-line', ['kind' => 'invoice'])
        @include('invoicing.partials.start-note', ['startDate' => $startDate])
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif

        <form class="report-controls panel-inset" method="get" action="{{ route('sales') }}" aria-label="Which invoices">
            <div class="field"><label for="i-status">Status</label><select id="i-status" name="status">
                <option value="">Every status</option>
                @foreach (InvoicesController::STATUSES as $value => $label)
                    <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="field wide"><label for="i-customer">Customer</label><select id="i-customer" name="customer">
                <option value="">Every customer</option>
                @foreach ($customers as $customer)
                    <option value="{{ $customer->id }}" @selected((string) $customer->id === $filters['customer'])>{{ $customer->name }}</option>
                @endforeach
            </select></div>
            <div class="field"><label for="i-from">Issued from</label><input type="date" id="i-from" name="from" value="{{ $filters['from'] }}"></div>
            <div class="field"><label for="i-to">To</label><input type="date" id="i-to" name="to" value="{{ $filters['to'] }}"></div>
            <label class="choice"><input type="checkbox" name="void" value="1" @checked($filters['void'])> Show void invoices</label>
            <button type="submit" class="button secondary">Show</button>
        </form>

        <section class="panel" aria-labelledby="i-list">
            <div class="panel-heading"><div><p class="eyebrow">{{ $filters['void'] ? 'Void invoices shown' : 'Void invoices hidden' }}</p><h2 id="i-list">{{ Figures::count(count($rows), 'invoice', 'invoices') }}</h2></div></div>
            @if ($rows === [])
                <p>No invoice matches. Choose another status, customer or dates.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Invoices, newest first</caption>
                    <thead><tr><th scope="col">Number</th><th scope="col">Customer</th><th scope="col">Issued</th><th scope="col">Due</th><th scope="col" class="num">Total</th><th scope="col" class="num">Open</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php($name = $row['contact_id'] === null ? null : ($names[$row['contact_id']] ?? null))
                            <tr @if ($row['status'] === 'void') class="is-void" @endif>
                                <td class="lead">
                                    @if ($row['draft'])
                                        @can('manage-sales')<a href="{{ route('sales.drafts.edit', $row['id']) }}">Draft<span class="visually-hidden">{{ $name === null ? ', no customer yet' : ', '.$name }}</span></a>@else Draft @endcan
                                    @else
                                        <a class="entry-no" href="{{ route('sales.invoice', $row['invoice_id']) }}">{{ $row['number'] }}</a>@if ($row['carried_in']) <span class="chip">Carried in</span>@endif
                                    @endif
                                </td>
                                <td data-label="Customer">@if ($name === null)<span class="muted-cell">No customer yet</span>@else<a href="{{ route('sales.customer', $row['contact_id']) }}">{{ $name }}</a>@endif</td>
                                <td data-label="Issued">@if ($row['issue_date'] !== null)<time datetime="{{ $row['issue_date'] }}">{{ Figures::short($row['issue_date']) }}</time>@else<span class="muted-cell">No date yet</span>@endif</td>
                                <td data-label="Due">@if ($row['due_date'] !== null)<time datetime="{{ $row['due_date'] }}">{{ Figures::short($row['due_date']) }}</time>@endif</td>
                                <td class="num main-amount" data-label="Total">@if ($row['total_minor'] !== null){{ $money($row['total_minor']) }}@else<span class="muted-cell">Not worked out</span>@endif</td>
                                <td class="num" data-label="Open">@if ($row['draft'])<span class="muted-cell">Not issued</span>@else{{ $money($row['open_minor']) }}@endif</td>
                                <td data-label="Status"><span class="{{ $chips[$row['status']] ?? 'chip' }}">{{ $row['status_label'] }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full">Open on <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Open">{{ $money($openTotal) }}</td><td class="hide-phone"></td></tr></tfoot>
                </table>
            @endif
            <p class="sign-rule">One status each, the first that applies: void, written off, paid, overdue, part paid, open. A draft has no number until it is issued. Carried-in invoices keep the number they had in the old books.@if ($filters['void']) A void invoice keeps its number; its figures are struck through and count nothing.@endif</p>
        </section>
    </div>
@endsection
