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
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Controllers\Expenses\ExpensesController')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Models\Expense')
@use('App\Support\BooksIcons')

@section('title', 'Expenses')
@section('heading', 'Expenses')
@section('actions')
    @can('record-expenses')
        <a class="button primary" href="{{ route('expenses.create') }}">New expense</a>
        <a class="button secondary" href="{{ route('expenses.refunds.create') }}">Record a refund</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">@if ($onAccount !== null)The documents with any line on {{ ExpenseWords::account($onAccount) }}.@else{{ 'Money out of your bank and card accounts, newest first: expenses, vendor refunds (a minus) and sales tax payments.' }}@endif Amounts as recorded, on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    @include('expenses.partials.tabs', ['current' => 'expenses'])
    <div class="stack-lg">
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
                @foreach (ExpensesController::KINDS as $value => $label)
                    <option value="{{ $value }}" @selected($typed['kind'] === $value)>{{ $label }}</option>
                @endforeach
            </select></div>
            <label class="choice"><input type="checkbox" name="no_receipt" value="1" @checked($typed['no_receipt'])> No receipt</label>
            <label class="choice"><input type="checkbox" name="void" value="1" @checked($typed['void'])> Show voids</label>
            <button type="submit" class="button secondary">Show</button>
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
                <div class="panel-heading"><div><p class="eyebrow"><time datetime="{{ $filter->from }}">{{ Figures::words($filter->from) }}</time> to <time datetime="{{ $filter->to }}">{{ Figures::words($filter->to) }}</time> · {{ implode(' · ', $asked) }}</p><h2 id="x-list">{{ Figures::count($report->count, 'document', 'documents') }}@if ($voids > 0), {{ Figures::count($voids, 'void', 'void') }}@endif</h2></div></div>
                @if ($report->rows === [])
                    <p>Nothing is recorded that matches. Choose other dates, or another vendor, account or kind.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Expenses, refunds and tax payments from {{ Figures::words($filter->from) }} to {{ Figures::words($filter->to) }}, newest first</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Document</th><th scope="col">Vendor</th><th scope="col">Paid from or into</th><th scope="col">Account</th><th scope="col">Receipt</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($report->rows as $row)
                                @php($how = ExpenseWords::method($row['method'], $row['reference']))
                                <tr @if ($row['void_date'] !== null) class="is-void" @endif>
                                    <td data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td>
                                    <td class="lead"><a class="entry-no" href="{{ route('expenses.show', $row['id']) }}">{{ $row['label'] }}</a>@if ($how !== '') <span class="doc-ref">{{ $how }}</span>@endif @if ($row['void_date'] !== null)<div class="chips"><span class="chip off">Void {{ Figures::short($row['void_date']) }}</span></div>@endif</td>
                                    <td data-label="Vendor">@if ($row['vendor'] === null)<span class="muted-cell">No vendor</span>@else{{ $row['vendor'] }}@endif</td>
                                    <td data-label="{{ $row['kind'] === Expense::KIND_VENDOR_REFUND ? 'Paid into' : 'Paid from' }}">{{ ExpenseWords::account($row['money_account']) }}</td>
                                    <td data-label="Account">@if ($row['account'] === null){{ $row['account_words'] }}@else<span class="code">{{ $row['account']->code }}</span> {{ $row['account']->name }}@endif</td>
                                    <td data-label="Receipt">@if ($row['receipts'] === 0)<span class="receipt-mark none">No receipt</span>@else<span class="receipt-mark">{{ BooksIcons::svg('clip') }}<span>{{ Figures::count($row['receipts'], 'receipt', 'receipts') }}</span></span>@endif</td>
                                    <td class="num" data-label="Amount">{{ Settling::plain($row['amount']->minor()) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><td class="full">@if ($voids > 0){{ $voids === 1 ? 'Total, the void one left out' : 'Total, the void ones left out' }}@elseif ($onAccount !== null)Total of the documents listed @else Total of what is listed @endif</td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num" data-label="Amount">{{ Settling::plain($report->total->minor()) }}</td></tr></tfoot>
                    </table>
                    @if ($report->lastPage > 1)
                        @php($first = ($report->page - 1) * App\Expenses\ExpenseList::PER_PAGE + 1)
                        @php($query = array_filter(['from' => $filter->from, 'to' => $filter->to, 'vendor' => $typed['vendor'], 'account' => $typed['account'], 'money' => $typed['money'], 'kind' => (string) $filter->kind, 'no_receipt' => $filter->noReceipt ? '1' : '', 'void' => $filter->showVoids ? '1' : ''], static fn (string $value): bool => $value !== ''))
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
                <p class="sign-rule">A refund is a minus: money a vendor paid back. "Split" is one payment across several accounts; its lines are on its page. @if ($filter->showVoids)A void document keeps its number; its row is struck through and counts nothing. Hide voids to see only what stands.@else{{ 'A void document is left out unless voids are shown.' }}@endif</p>
            </section>
        @endif
    </div>
@endsection
