@extends('anvil-ui::layouts.app')

{{--
    Expenses: money out of the bank and card accounts, newest first (ExpensesController@index;
    mockups/books-0.8, BM128, BM130 and BM131).
      report         App\Expenses\ExpenseListReport, or null when the dates can't be read
      laterVoids     App\Http\Expenses\LaterVoids' note, or null
      today          the date the list is read on
      problems       App\Http\Books\Problems: the dates
      typed          from, to, vendor, account, money, kind, no_receipt, void: the filters as asked for
      onAccount      the account the list is asked for, or null
      vendor         the vendor it is asked for, or null
      moneyAccount   the bank or card account it is asked for, or null
      vendors        list of [id, name]
      accounts       groups of the accounts a line may be on
      moneyAccounts  groups of the bank and card accounts
      kinds          the kinds offered: value => words
      billsStart     the start date for bills, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Controllers\Expenses\ExpensesController')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')

@section('title', 'Expenses')
@section('heading', 'Expenses')
@section('actions')
    @can('record-expenses')
        <a class="button primary" href="{{ route('expenses.create') }}">New expense</a>
        <a class="button secondary" href="{{ route('expenses.refunds.create') }}">Record a refund</a>
    @endcan
@endsection

@php
    // The list shown, as an address: for its CSV and its other pages.
    $query = $report === null ? [] : array_filter(['from' => $report->filter->from, 'to' => $report->filter->to, 'vendor' => $typed['vendor'], 'account' => $typed['account'], 'money' => $typed['money'], 'kind' => (string) $report->filter->kind, 'no_receipt' => $report->filter->noReceipt ? '1' : '', 'void' => $report->filter->showVoids ? '1' : ''], static fn (string $value): bool => $value !== '');
@endphp

@section('content')
    <p class="page-lead">@if ($onAccount !== null)The documents with any line on {{ ExpenseWords::account($onAccount) }}.@else{{ 'Money out of your bank and card accounts, newest first: expenses, '.($billsStart === null ? '' : 'payments of bills, ').'vendor refunds (a minus) and sales tax payments.' }}@endif Amounts as recorded, on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    @include('expenses.partials.tabs', ['current' => 'expenses'])
    <div class="stack-lg">
        @include('recurring.partials.due-line', ['kind' => 'expense'])
        @include('books.partials.problems', ['title' => 'The list can\'t be shown for those dates.'])

        <form class="report-controls panel-inset" method="get" action="{{ route('expenses') }}" aria-label="Which expenses">
            <div class="field"><label for="x-from">From</label><input type="date" id="x-from" name="from" value="{{ $typed['from'] }}" {!! $problems->attributes('x-from') !!}>@include('books.partials.field-error', ['id' => 'x-from'])</div>
            <div class="field"><label for="x-to">To</label><input type="date" id="x-to" name="to" value="{{ $typed['to'] }}" {!! $problems->attributes('x-to') !!}>@include('books.partials.field-error', ['id' => 'x-to'])</div>
            <div class="field"><label for="x-vendor">Vendor</label><select id="x-vendor" name="vendor">
                <option value="">Every vendor</option>
                @foreach ($vendors as [$id, $label])
                    <option value="{{ $id }}" @selected((string) $id === $typed['vendor'])>{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="field wide"><label for="x-account">Account</label><select id="x-account" name="account">
                <option value="">Every account</option>
                @include('expenses.partials.options', ['groups' => $accounts, 'chosen' => $typed['account']])
            </select></div>
            <div class="field"><label for="x-from-acct">Paid from or into</label><select id="x-from-acct" name="money">
                <option value="">Every bank and card account</option>
                @include('expenses.partials.options', ['groups' => $moneyAccounts, 'chosen' => $typed['money']])
            </select></div>
            <div class="field"><label for="x-kind">Kind</label><select id="x-kind" name="kind">
                <option value="">Every kind</option>
                @foreach ($kinds as $value => $label)
                    <option value="{{ $value }}" @selected($typed['kind'] === $value)>{{ $label }}</option>
                @endforeach
            </select></div>
            <label class="choice"><input type="checkbox" name="no_receipt" value="1" @checked($typed['no_receipt'])> No receipt</label>
            <label class="choice"><input type="checkbox" name="void" value="1" @checked($typed['void'])> Show voids</label>
            <button type="submit" class="button secondary">Show</button>
            @if ($report !== null && $report->rows !== [])
                <a class="button secondary push" href="{{ route('expenses', $query + ['format' => 'csv']) }}">Download CSV</a>
            @endif
        </form>

        @if ($report !== null)
            @php
                $filter = $report->filter;
                $voids = $filter->showVoids ? $report->voids : 0;
                $asked = array_filter([
                    $onAccount === null ? null : ExpenseWords::account($onAccount),
                    $vendor?->name,
                    $moneyAccount === null ? null : ExpenseWords::account($moneyAccount),
                    $filter->kind === null ? null : ExpensesController::KINDS[$filter->kind],
                    $filter->noReceipt ? 'no receipt' : null,
                    $filter->showVoids ? 'voids shown' : 'voids hidden',
                ]);
            @endphp
            <section class="panel" aria-labelledby="x-list">
                <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $filter->from }}">{{ Figures::words($filter->from) }}</time> to <time datetime="{{ $filter->to }}">{{ Figures::words($filter->to) }}</time>, {{ implode(', ', $asked) }}</p><h2 id="x-list">{{ Figures::count($report->count, 'document', 'documents') }}@if ($voids > 0), {{ Figures::count($voids, 'void', 'void') }}@endif</h2></div></div>
                @if ($report->rows === [])
                    <p>Nothing is recorded that matches. Choose other dates, or another vendor, account or kind.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">{{ $billsStart === null ? 'Expenses, refunds and tax payments' : 'Money out' }} from {{ Figures::words($filter->from) }} to {{ Figures::words($filter->to) }}, newest first</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Document</th><th scope="col">Vendor</th><th scope="col">Paid from or into</th><th scope="col">Account</th><th scope="col">Receipt</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($report->rows as $row)
                                @include('expenses.partials.document-row', ['row' => $row, 'names' => true])
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><td class="full">@if ($voids > 0){{ $voids === 1 ? 'Total, the void one left out' : 'Total, the void ones left out' }}@elseif ($onAccount !== null)Total of the documents listed @else Total of what is listed @endif</td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Amount">{{ Settling::plain($report->total->minor()) }}</td></tr></tfoot>
                    </table>
                    @if ($report->lastPage > 1)
                        @php($first = ($report->page - 1) * App\Expenses\ExpenseList::PER_PAGE + 1)
                        <nav class="pager" aria-label="Pages of expenses">
                            <p>Documents {{ $first }} to {{ $first + count($report->rows) - 1 }} of {{ $report->count }}. The totals are of every page.</p>
                            <div class="cluster">
                                @if ($report->page > 1)
                                    <a class="button secondary small" href="{{ route('expenses', [...$query, 'page' => $report->page - 1]) }}#x-list">Newer</a>
                                @endif
                                @if ($report->page < $report->lastPage)
                                    <a class="button secondary small" href="{{ route('expenses', [...$query, 'page' => $report->page + 1]) }}#x-list">Older</a>
                                @endif
                            </div>
                        </nav>
                    @endif
                    @if ($onAccount !== null)
                        <dl class="figure-rows doc-totals">
                            <div><dt>Documents listed, whole amounts</dt><dd>{{ Settling::plain($report->total->minor()) }}</dd></div>
                            <div class="total-fig"><dt>Their lines on {{ ExpenseWords::account($onAccount) }}</dt><dd>{{ Settling::plain($report->onAccount->minor()) }}</dd></div>
                        </dl>
                    @else
                        <dl class="figure-rows doc-totals">
                            @foreach ($report->byMoneyAccount as $row)
                                <div><dt>From or into {{ ExpenseWords::account($row['account']) }}</dt><dd>{{ Settling::plain($row['amount']->minor()) }}</dd></div>
                            @endforeach
                            <div class="total-fig"><dt>Total</dt><dd>{{ Settling::plain($report->total->minor()) }}</dd></div>
                        </dl>
                    @endif
                @endif
                @if ($laterVoids !== null)
                    <div class="notice info" role="status"><strong>Why this total differs from {{ $laterVoids['month'] === null ? 'the income statement for these dates' : $laterVoids['month'].'\'s income statement' }}.</strong>
                        @foreach ($laterVoids['documents'] as $later)
                            <p>The total leaves out <a class="entry-no" href="{{ route('expenses.show', $later['id']) }}">{{ $later['label'] }}</a>'s {{ $later['amount'] }}: it was voided on <time datetime="{{ $later['void_date'] }}">{{ Figures::words($later['void_date']) }}</time> by <a class="entry-no" href="{{ route('journal.entry', $later['entry_id']) }}">{{ $later['entry'] }}</a>, after these dates. So the void is dated in {{ $later['void_month'] }}, and the books keep the {{ $later['amount'] }} where it was.@if ($later['figures'] !== null) The income statement shows {{ $later['figures']['account'] }} at {{ $later['figures']['shown'] }} for these dates, and at {{ $later['figures']['void_month'] }} for {{ $later['void_month'] }}.@endif</p>
                        @endforeach
                        @if ($laterVoids['more'] > 0)
                            <p>{{ Figures::count($laterVoids['more'], 'more document was', 'more documents were') }} voided after these dates.</p>
                        @endif
                    </div>
                @endif
                @if ($onAccount !== null)
                    <p class="sign-rule">A split document is listed whole when any of its lines is on the account, so the two totals can differ. The second total is what the account moved by these documents.</p>
                @endif
                <p class="sign-rule">A refund is a minus: money a vendor paid back. "Split" is one payment across several accounts; its lines are on its page. @if ($billsStart !== null)A bill is not listed here: it is not money out until it is paid. A payment of bills has no account of its own; the accounts are on the bills it paid. @endif @if ($filter->showVoids)A void document keeps its number; its row is struck through and counts nothing. Hide voids to see only what stands.@else{{ 'A void document is left out unless voids are shown.' }}@endif The CSV has a row for every line of every document the filters take.@if ($filter->showVoids) A void document's lines keep their amounts there, with the void's date beside them.@endif</p>
            </section>
        @endif
    </div>
@endsection
