@extends('anvil-ui::layouts.app')

{{--
    Bills (BillsController@index; mockups/books-0.11: BM272 bills, BM273 bills-void, and BM314 on a
    phone): every bill, newest first, with what is owed on each today.
      report    App\Bills\BillListReport, or null when the dates can't be read
      today     today's date, which the amounts and statuses are of
      problems  App\Http\Books\Problems
      typed     status, vendor, from, to, void: as asked for
      vendors   list of [id, name]
      hasPayments  whether any bill payment was recorded: their CSV, of the same dates, is offered
--}}

@use('App\Bills\BillsHome')
@use('App\Bills\Payables')
@use('App\Http\Bills\BillWords')
@use('App\Http\Books\Figures')
@use('App\Http\Controllers\Bills\BillsController')
@use('App\Http\Sales\Settling')

@php
    // The list shown, as an address: for its CSV and its other pages.
    $query = array_filter(['status' => $typed['status'], 'vendor' => $typed['vendor'], 'from' => $typed['from'], 'to' => $typed['to'], 'void' => $typed['void'] ? '1' : ''], static fn (string $value): bool => $value !== '');
@endphp

@section('title', 'Bills')
@section('heading', 'Expenses')
@can('record-expenses')
    @section('actions')
        <a class="button primary" href="{{ route('expenses.bills.create') }}">New bill</a><a class="button secondary" href="{{ route('expenses.bills.payments.run') }}">Record bill payments</a><a class="button secondary" href="{{ route('expenses.bills.credits.create') }}">Record a vendor credit</a>
    @endsection
@endcan

@section('content')
    <p class="page-lead">Bills from the newest. What is <span class="term">owed</span> on a bill is its total less what has been paid or credited. Amounts on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    @include('expenses.partials.tabs', ['current' => 'expenses.bills'])
    <div class="stack-lg">
        @include('recurring.partials.due-line', ['kind' => 'bill'])
        @include('books.partials.problems', ['title' => 'The list can\'t be shown for those dates.'])

        <form class="report-controls panel-inset" method="get" action="{{ route('expenses.bills') }}" aria-label="Which bills" novalidate>
            <div class="field"><label for="b-status">Status</label><select id="b-status" name="status">
                <option value="">Every status</option>
                @foreach (BillsController::STATUSES as $status)
                    <option value="{{ $status }}" @selected($typed['status'] === $status)>{{ Payables::STATUS_LABELS[$status] }}</option>
                @endforeach
                <option value="{{ BillsController::DUE_SOON }}" @selected($typed['status'] === BillsController::DUE_SOON)>Due in the next {{ BillsHome::DUE_SOON }} days</option>
            </select></div>
            <div class="field wide"><label for="b-vendor">Vendor</label><select id="b-vendor" name="vendor">
                <option value="">Every vendor</option>
                @foreach ($vendors as [$id, $label])
                    <option value="{{ $id }}" @selected((string) $id === $typed['vendor'])>{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="field"><label for="b-from">Dated from</label><input type="date" id="b-from" name="from" value="{{ $typed['from'] }}" {!! $problems->attributes('b-from') !!}>@include('books.partials.field-error', ['id' => 'b-from'])</div>
            <div class="field"><label for="b-to">To</label><input type="date" id="b-to" name="to" value="{{ $typed['to'] }}" {!! $problems->attributes('b-to') !!}>@include('books.partials.field-error', ['id' => 'b-to'])</div>
            <label class="choice"><input type="checkbox" name="void" value="1" @checked($typed['void'])> Show void bills</label>
            <button type="submit" class="button secondary">Show</button>
            @if ($report !== null && $report->rows !== [])
                <a class="button secondary push" href="{{ route('expenses.bills', $query + ['format' => 'csv']) }}">Download CSV</a>
            @endif
            @if ($hasPayments && ! $problems->any())
                <a class="button secondary @if ($report === null || $report->rows === []) push @endif" href="{{ route('expenses.bills', array_intersect_key($query, ['from' => '', 'to' => '', 'void' => '']) + ['format' => 'payments']) }}">Download payments</a>
            @endif
        </form>

        @if ($report !== null)
            @php
                $filter = $report->filter;
                $voidsShown = $filter->showVoids || $filter->status === Payables::STATUS_VOID;
            @endphp
            <section class="panel" aria-labelledby="b-list">
                <div class="panel-heading"><div><p class="eyebrow">{{ $voidsShown ? 'Void bills shown' : 'Void bills hidden' }}</p><h2 id="b-list">{{ Figures::count($report->count, 'bill', 'bills') }}</h2></div></div>
                @if ($report->rows === [])
                    <p>No bill matches. Choose another status, vendor or dates.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Bills, newest first</caption>
                        <thead><tr><th scope="col">Bill</th><th scope="col">Vendor</th><th scope="col">Bill date</th><th scope="col">Due</th><th scope="col" class="num">Total</th><th scope="col" class="num">Owed</th><th scope="col">Status</th></tr></thead>
                        <tbody>
                            @foreach ($report->rows as $row)
                                <tr @if ($row['status'] === Payables::STATUS_VOID) class="is-void" @endif>
                                    <td class="lead"><a class="entry-no" href="{{ route('expenses.bills.show', $row['bill_id']) }}">{{ $row['label'] }}</a>@if ($row['number'] !== null) <span class="doc-ref">{{ $row['number'] }}</span>@endif @if ($row['carried_in']) <span class="chip">Carried in</span>@endif</td>
                                    <td data-label="Vendor"><a href="{{ route('expenses.vendors.show', $row['contact_id']) }}">{{ $row['vendor'] }}</a></td>
                                    <td data-label="Bill date"><time datetime="{{ $row['bill_date'] }}">{{ Figures::short($row['bill_date']) }}</time></td>
                                    <td data-label="Due"><time datetime="{{ $row['due_date'] }}">{{ Figures::short($row['due_date']) }}</time></td>
                                    <td class="num main-amount" data-label="Total">{{ Settling::plain($row['total_minor']) }}</td>
                                    <td class="num" data-label="Owed">{{ Settling::plain($row['owed_minor']) }}</td>
                                    <td data-label="Status"><span class="chip {{ BillWords::CHIPS[$row['status']] }}">{{ $row['status_label'] }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><td class="full">Owed on <time datetime="{{ $report->date }}">{{ Figures::short($report->date) }}</time></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Owed">{{ Settling::plain($report->owedMinor) }}</td><td class="hide-phone"></td></tr></tfoot>
                    </table>
                    @if ($report->lastPage > 1)
                        @php($first = ($report->page - 1) * App\Bills\BillList::PER_PAGE + 1)
                        <nav class="pager" aria-label="Pages of bills">
                            <p>Bills {{ $first }} to {{ $first + count($report->rows) - 1 }} of {{ $report->count }}. What is owed is of every page.</p>
                            <div class="cluster">
                                @if ($report->page > 1)
                                    <a class="button secondary small" href="{{ route('expenses.bills', [...$query, 'page' => $report->page - 1]) }}#b-list">Newer</a>
                                @endif
                                @if ($report->page < $report->lastPage)
                                    <a class="button secondary small" href="{{ route('expenses.bills', [...$query, 'page' => $report->page + 1]) }}#b-list">Older</a>
                                @endif
                            </div>
                        </nav>
                    @endif
                @endif
                <p class="sign-rule">One status each, the first that applies: void, paid, overdue, part paid, open. A bill is <span class="term">overdue</span> from the day after its due date. The number beside a bill's name is the vendor's own.@if ($voidsShown) A void bill keeps its number; its figures are struck through and count nothing.@endif</p>
            </section>
        @endif
    </div>
@endsection
