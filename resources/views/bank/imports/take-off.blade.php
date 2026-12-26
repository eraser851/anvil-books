@extends('anvil-ui::layouts.app')

{{--
    Taking an import off whole (ImportsController; mockups/books-0.9, import-take-off and import-take-off-refused).
      import, account   what it is about
      reason            as typed
      stays             whether something stands in the way; then matched lists the lines that do, each with its match's id, and matchedCount counts them
      dates             the first and last day of its lines
      names             people's names by id
      problems          App\Http\Books\Problems
--}}

@use('Anvil\Core\Clock')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Controllers\Banking\ImportsController')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $file = BankPages::importName($import);
    [$first, $last] = $dates;
    $on = Clock::local($import->imported_at)->format('Y-m-d');
    $one = $import->new_count === 1;
    $count = number_format($import->new_count);
    $title = $import->file_name === null ? 'Take off '.($one ? 'the line typed by hand' : 'the lines typed by hand') : "Take off {$file}";
@endphp

@section('title', $title)
@section('eyebrow', 'Imports')
@section('heading', $title)

@section('content')
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => $stays ? 'This import cannot be taken off now.' : 'The import wasn\'t taken off.'])
        <form method="post" action="{{ route('bank.imports.take-off.store', $import) }}" class="panel" novalidate aria-label="{{ $title }}">
            @csrf
            <dl class="entry-facts">
                <div><dt>Account</dt><dd>{{ BankPages::account($account) }}</dd></div>
                <div><dt>Lines</dt><dd>{{ $count }}, <time datetime="{{ $first }}">{{ Figures::words($first) }}</time>@if ($last !== $first) to <time datetime="{{ $last }}">{{ Figures::words($last) }}</time>@endif</dd></div>
                <div><dt>Imported</dt><dd><time datetime="{{ $on }}">{{ Figures::words($on) }}</time>@if (isset($names[$import->imported_by])) by {{ $names[$import->imported_by] }}@endif</dd></div>
            </dl>
            @if ($stays)
                @if ($matched !== [])
                    <table class="amount-table rtable money-lines">
                        <caption class="visually-hidden">The matched lines of {{ $file }}</caption>
                        <thead><tr><th scope="col">Matched line</th><th scope="col">Date</th><th scope="col" class="num">Amount</th><th scope="col"><span class="visually-hidden">Its match</span></th></tr></thead>
                        <tbody>
                            @foreach ($matched as ['line' => $line, 'match' => $match])
                                <tr><td class="lead">{{ BankPages::words($line) }}</td><td data-label="Date"><time datetime="{{ Dates::plain($line->line_date) }}">{{ Figures::short(Dates::plain($line->line_date)) }}</time></td><td class="num main-amount" data-label="Amount">{{ Settling::plain($line->amount_minor) }}</td><td class="act"><a href="{{ route('bank.matches.show', $match) }}">Open<span class="visually-hidden"> its match{{ BankPages::which($line) }}</span></a></td></tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($matchedCount > count($matched))<p class="help">And {{ number_format($matchedCount - count($matched)) }} more.</p>@endif
                @endif
                <div class="cluster form-actions"><a class="button secondary" href="{{ route('bank.imports') }}">Back to imports</a></div>
            @else
                <ul class="defs">
                    <li>{{ $one ? 'Its line stops' : "Its {$count} lines stop" }} counting everywhere: among the lines to match, in the running balance and when a file is read.{{ $import->file_name === null ? '' : ' The file can then be read again.' }}</li>
                    <li>{{ $one ? 'The line is not matched' : 'None of its lines is matched' }}, so nothing in the books is touched.</li>
                    <li><strong>The import and its {{ $one ? 'line stay' : 'lines stay' }} in the history, marked taken off, with your reason.</strong></li>
                </ul>
                <div class="form-grid after-text">
                    <div class="field span-all"><label for="o-reason">Reason</label><textarea id="o-reason" name="reason" rows="2" maxlength="{{ ImportsController::REASON_LIMIT }}" {!! $problems->attributesWithHelp('o-reason') !!}>{{ $reason }}</textarea><p class="help" id="o-reason-help">The wrong account, for example.</p>@include('books.partials.field-error', ['id' => 'o-reason'])</div>
                </div>
                <div class="cluster form-actions"><button type="submit" class="button primary">{{ $one ? 'Take this line off' : "Take these {$count} lines off" }}</button><a class="button secondary" href="{{ route('bank.imports') }}">Cancel</a></div>
            @endif
        </form>
    </div>
@endsection
