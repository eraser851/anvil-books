@extends('anvil-ui::layouts.app')

{{--
    Expenses, Vendors: what each was paid and is owed (VendorsController@index; mockups/books-0.8,
    BM178).
      vendors  App\Expenses\VendorReading::all()
      today    the date the list is read on
      year     its year
      withBills  whether bills have a start date
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Support\BooksIcons')

@section('title', 'Vendors')
@section('heading', 'Expenses')
@section('actions')
    @can('manage-contacts')
        <a class="button primary" href="{{ route('contacts.create', ['vendor' => 1]) }}">Add a vendor</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">The contacts marked as vendors, with what was paid to each by {{ $withBills ? 'expenses, payments of bills, refunds and tax payments' : 'expense, refund and tax payment documents' }}, and what each is owed on payables, on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    @include('expenses.partials.tabs', ['current' => 'expenses.vendors'])
    <div class="stack-lg">
        @if ($vendors === [])
            <section class="panel empty-state" aria-label="No vendors yet">
                {{ BooksIcons::svg('expenses') }}
                <p><strong>No vendors yet</strong></p>
                <p>A vendor is a contact you pay. Add one here, or mark a contact you have as a vendor on its page.</p>
            </section>
        @else
            <section class="panel" aria-labelledby="v-list">
                <div class="panel-heading"><div><p class="eyebrow">Paid this year and last year, on <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></p><h2 id="v-list">{{ Figures::count(count($vendors), 'vendor', 'vendors') }}</h2></div><a class="button secondary small" href="{{ route('expenses.vendors', ['format' => 'csv']) }}">Download CSV</a></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Vendors, what was paid to each in {{ $year }} and {{ $year - 1 }}, and payables owed</caption>
                    <thead><tr><th scope="col">Vendor</th><th scope="col">Default account</th><th scope="col" class="num">Paid in {{ $year }}</th><th scope="col" class="num">Paid in {{ $year - 1 }}</th><th scope="col" class="num">Payables owed</th></tr></thead>
                    <tbody>
                        @foreach ($vendors as $row)
                            <tr>
                                <td class="lead"><a href="{{ route('expenses.vendors.show', $row['contact']) }}">{{ $row['contact']->name }}</a>@if (! $row['contact']->is_vendor) <span class="chip">Not marked a vendor</span>@endif @if ($row['contact']->retired_at !== null) <span class="chip off">Retired</span>@endif</td>
                                <td class="full" data-label="Default account">@if ($row['default_account'] === null)<span class="muted-cell">None</span>@else<span class="code">{{ $row['default_account']->code }}</span> {{ $row['default_account']->name }}@if ($row['default_account']->isRetired()) (retired)@endif @endif</td>
                                <td class="num main-amount" data-label="Paid in {{ $year }}">{{ Settling::plain($row['paid_this_year']->minor()) }}</td>
                                <td class="num" data-label="Paid in {{ $year - 1 }}">{{ Settling::plain($row['paid_last_year']->minor()) }}</td>
                                <td class="num" data-label="Payables owed">{{ Settling::plain($row['payables']->minor()) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="sign-rule">Paid is from documents only: expenses{{ $withBills ? ', payments of bills' : '' }} and tax payments, less refunds, voids left out, each by its own date in the calendar year. {{ \App\Expenses\PaidToVendors::NOT_COUNTED }} Payables owed is from the ledger.@if ($withBills) What of it is due, and when, is under <a href="{{ route('expenses.owed') }}">What you owe</a>.@endif</p>
            </section>
        @endif
    </div>
@endsection
