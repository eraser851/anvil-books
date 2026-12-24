@extends('anvil-ui::layouts.app')

{{--
    A finished statement's report (FinishedStatementsController@show; mockups/books-0.9: reconcile-report and
    reconcile-report-since). The first panel is what prints: the rest is left off (.no-print). An undone statement has
    no report: its matches may have changed since, so only what was kept with it is said.
      statement   App\Models\Reconciliation; end: its end date; undo: its App\Models\ReconciliationUndo, or null
      account     App\Models\LedgerAccount
      report      App\Banking\BankStatement, or null once it is undone; sums, inTheBooks: App\Http\Banking\StatementWords
      since       what was posted after it with a date by its end, as BankPages::inTheBooks() gives it
      lastEntry   the number of the last entry there was, or null
      names       people's names by id
      lastFour    the last four of the account's number, or null
      business    the business's name
      latest      the account's latest that stands, or null; statements: every one it finished
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $name = BankPages::account($account);
    $on = Clock::local($statement->finished_at)->format('Y-m-d');
    $off = $undo === null ? null : Clock::local($undo->undone_at)->format('Y-m-d');
    $by = static fn (?int $id): string => isset($names[$id]) ? " by {$names[$id]}" : '';
@endphp

@section('title', 'Reconciliation report')
@section('eyebrow', "Bank, {$name}")
@section('heading', 'Reconciliation report')
@section('actions')
    @if ($report !== null)
        <a class="button secondary" href="{{ route('bank.statements.show', [$statement, 'format' => 'csv']) }}">{{ Icon::svg('download') }}<span>Download CSV</span></a>
    @else
        <div class="chips"><span class="chip off">Undone</span></div>
    @endif
@endsection

@section('content')
    <div class="stack-lg bank">
        <div class="no-print stack-lg">@include('bank.partials.news')</div>
        @if ($report === null)
            <div class="notice warning" role="status"><strong>Undone on <time datetime="{{ $off }}">{{ Figures::words($off) }}</time>{{ $by($undo->undone_by) }}:</strong> {{ $undo->reason }}</div>
            <section class="panel" aria-labelledby="rp-h">
                <div class="panel-heading"><div><p class="eyebrow">{{ $name }}</p><h2 id="rp-h">What it was agreed at</h2></div></div>
                <dl class="entry-facts">
                    <div><dt>The statement ended on</dt><dd><time datetime="{{ $end }}">{{ Figures::words($end) }}</time></dd></div>
                    <div><dt>Closing balance</dt><dd>{{ BankPages::balanceWords($account, $statement->closing_minor) }}</dd></div>
                    <div><dt>The books' balance</dt><dd>{{ BankPages::balanceWords($account, $statement->book_minor) }}</dd></div>
                    <div><dt>Outstanding</dt><dd>{{ $statement->outstanding_count }}, {{ Settling::plain($statement->outstanding_minor) }}</dd></div>
                    @if ($statement->straddling_count > 0)<div><dt>On the other side of the end date</dt><dd>{{ $statement->straddling_count }}, {{ Settling::plain($statement->straddling_minor) }}</dd></div>@endif
                    <div><dt>Bank lines since the bank start</dt><dd>{{ $statement->bank_line_count }}</dd></div>
                    <div><dt>Finished</dt><dd><time datetime="{{ $on }}">{{ Figures::words($on) }}</time>{{ $by($statement->finished_by) }}</dd></div>
                </dl>
                <p class="sign-rule">Its lines are not listed: once it was undone its matches could be taken off, so they may not be what they were.</p>
            </section>
        @else
            <section class="panel statement" aria-labelledby="rp-h">
                <div class="statement-head"><p class="business">{{ $business }}</p><h2 class="title" id="rp-h">{{ $name }}, reconciled</h2><p class="when">{{ $lastFour === null ? 'Statement' : "Statement of the account ending {$lastFour}," }} to <time datetime="{{ $end }}">{{ Figures::words($end) }}</time></p></div>
                @include('bank.statements.sums')
                <h3 class="field-label">Outstanding on {{ Figures::words($end) }}</h3>
                @include('bank.statements.outstanding', ['items' => $inTheBooks['outstanding'], 'total' => $report->outstandingTotal(), 'left' => intdiv(count($report->undone), 2), 'caption' => 'Outstanding'])
                @if ($report->straddling !== [])
                    <h3 class="field-label">Matched, with its two dates apart</h3>
                    @include('bank.statements.straddling', ['matches' => $report->straddling, 'books' => $inTheBooks['straddling']])
                @endif
                <h3 class="field-label">On this statement: {{ Figures::count(count($report->lines), 'bank line', 'bank lines') }}</h3>
                <table class="amount-table rtable money-lines">
                    <caption class="visually-hidden">Bank lines on this statement and what they are in the books</caption>
                    <thead><tr><th scope="col">The bank's line</th><th scope="col">Date</th><th scope="col">In the books</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Balance</th></tr></thead>
                    <tbody>
                        <tr class="group-row"><td class="full" colspan="4">The bank's balance at the start, <time datetime="{{ $report->openingDate() }}">{{ Figures::words($report->openingDate()) }}</time></td><td class="num" data-label="Balance">{{ BankPages::balance($account, $report->opening) }}</td></tr>
                        @foreach ($report->lines as $line)
                            <tr>
                                <td class="lead">{{ BankPages::shown($line->description) }}</td>
                                <td class="full" data-label="Date"><time datetime="{{ $line->date }}">{{ Figures::short($line->date) }}</time></td>
                                <td class="full" data-label="In the books">@forelse ($inTheBooks['lines'][$loop->index] as $item)@if ($item['url'] !== null)<a class="entry-no" href="{{ $item['url'] }}">{{ $item['name'] }}</a>@else{{ $item['name'] }}@endif{{ $loop->remaining > 1 ? ', ' : ($loop->remaining === 1 ? ' and ' : '') }}@empty Other lines of the bank's: together they come to 0.00 @endforelse</td>
                                <td class="num" data-label="Amount">{{ Settling::plain($line->amountMinor) }}</td>
                                <td class="num" data-label="Balance">{{ BankPages::balance($account, $line->balance) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="sign-rule">Finished <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>{{ $by($statement->finished_by) }}{{ $lastEntry === null ? '' : ", on the entries up to {$lastEntry}" }}. This report says the same whenever it is opened.</p>
            </section>
            <p class="help no-print">To print it, use your browser's Print. The report prints alone: what follows here is left off.</p>
            @if ($since !== [])
                <section class="panel no-print" aria-labelledby="rs-h">
                    <div class="panel-heading"><div><p class="eyebrow">After the report</p><h2 id="rs-h">Recorded since this was finished</h2></div></div>
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Entries dated by {{ Figures::words($end) }}, posted after the report</caption>
                        <thead><tr><th scope="col">Entry</th><th scope="col">Dated</th><th scope="col">Posted</th><th scope="col">What</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($since as $item)
                                @php
                                    $entry = $report->recordedSince[$loop->index]->line->entry;
                                    $posted = Clock::local($entry->posted_at)->format('Y-m-d');
                                @endphp
                                <tr>
                                    <td class="lead"><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a></td>
                                    <td class="full" data-label="Dated"><time datetime="{{ $item['date'] }}">{{ Figures::short($item['date']) }}</time></td>
                                    <td class="full" data-label="Posted"><time datetime="{{ $posted }}">{{ Figures::short($posted) }}</time></td>
                                    <td class="full" data-label="What">{{ $item['name'] === $entry->number ? $item['words'] : "{$item['name']}, {$item['words']}" }}</td>
                                    <td class="num" data-label="Amount">{{ Settling::plain($item['amount']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="sign-rule">The report above does not change. On the next statement these show as outstanding until the bank has them.</p>
                </section>
            @endif
        @endif
        @can('reconcile-bank')
            @if ($latest?->id === $statement->id)
                <section class="panel no-print" aria-labelledby="ru-h">
                    <div class="panel-heading"><div><p class="eyebrow">Correcting</p><h2 id="ru-h">Undo this statement</h2></div></div>
                    <p>It is the latest finished statement of {{ $name }}, so it can be undone, with a reason. Its matches stay.</p>
                    <div class="cluster facts-note"><a class="button secondary" href="{{ route('bank.statements.undo', $statement) }}">Undo this statement</a></div>
                </section>
            @endif
        @endcan
        @if (count($statements) > 1)
            <section class="panel no-print" aria-labelledby="ra-h">
                <div class="panel-heading"><div><p class="eyebrow">{{ $name }}</p><h2 id="ra-h">Finished statements</h2></div></div>
                @include('bank.statements.list', ['here' => $statement->id])
            </section>
        @endif
    </div>
@endsection
