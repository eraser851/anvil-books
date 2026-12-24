@extends('anvil-ui::layouts.app')

{{--
    An import's own page, and what is shown right after it (ImportsController@show; mockups/books-0.9, import-done).
      import   App\Models\BankImport, with its removal
      account  App\Models\LedgerAccount
      names    people's names by id
      lines    a page of its App\Models\BankLine
--}}

@use('Anvil\Core\Clock')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $file = BankPages::importName($import);
    $typed = $import->file_name === null;
    [$first, $last] = [Dates::plain($import->first_date), Dates::plain($import->last_date)];
    $on = Clock::local($import->imported_at)->format('Y-m-d');
    $off = $import->removal === null ? null : Clock::local($import->removal->removed_at)->format('Y-m-d');
    $news = session('bank_import');
    $came = $import->new_count === 1 ? '1 line came in' : number_format($import->new_count).' lines came in';
    $heading = $news === 'done' ? $came : $file;
    $counts = [
        ['New, brought in', $import->new_count],
        ['New, left out by you', $import->left_out_count],
        ['Looked like a line already here, left out', $import->looks_alike_count],
        ['Already here, left out', $import->already_here_count],
        ['On or before the bank start', $import->before_start_count],
        ['In a reconciled statement', $import->reconciled_count],
    ];
@endphp

@section('title', $heading)
@section('eyebrow', $news === 'done' ? 'Import a file' : 'Imports')
@section('heading', $heading)
@if ($off !== null)
    @section('actions')
        <div class="chips"><span class="chip off">Taken off</span></div>
    @endsection
@endif

@section('content')
    <div class="stack-lg bank">
        @if ($news === 'done')
            <div class="notice success" role="status"><strong>{{ $file }} is imported.</strong> <p>Nothing was posted: the lines are to match.</p></div>
        @elseif ($news === 'again')
            <div class="notice info" role="status"><strong>This form was sent already.</strong> <p>{{ $file }} was imported once; nothing new was brought in.</p></div>
        @elseif ($news === 'off')
            <div class="notice success" role="status"><strong>{{ $file }} is taken off.</strong> <p>Its lines no longer count.{{ $typed ? '' : ' The file can be read again.' }}</p></div>
        @elseif ($news === 'off-again')
            <div class="notice info" role="status"><strong>{{ $file }} was taken off already.</strong> <p>Nothing changed.</p></div>
        @endif
        <section class="panel" aria-labelledby="id-h">
            <h2 id="id-h" class="visually-hidden">About this import</h2>
            <dl class="entry-facts">
                <div><dt>Account</dt><dd>{{ BankPages::account($account) }}</dd></div>
                <div><dt>File</dt><dd>{{ $file }}@if ($import->size_bytes !== null), {{ number_format($import->size_bytes) }} bytes @endif</dd></div>
                <div><dt>{{ $typed ? 'Lines' : 'Lines in the file' }}</dt><dd>{{ number_format($import->file_lines) }}, <time datetime="{{ $first }}">{{ Figures::words($first) }}</time>@if ($last !== $first) to <time datetime="{{ $last }}">{{ Figures::words($last) }}</time>@endif</dd></div>
                @if ($import->bank_balance_minor !== null && $import->bank_balance_date !== null)<div><dt>The bank's balance</dt><dd>{{ BankPages::balanceWords($account, $import->bank_balance_minor) }} on <time datetime="{{ Dates::plain($import->bank_balance_date) }}">{{ Figures::words(Dates::plain($import->bank_balance_date)) }}</time></dd></div>@endif
                <div><dt>{{ $typed ? 'Typed' : 'Imported' }}</dt><dd><time datetime="{{ $on }}">{{ Figures::words($on) }}</time>@if (isset($names[$import->imported_by])) by {{ $names[$import->imported_by] }}@endif</dd></div>
                @if ($off !== null)<div><dt>Taken off</dt><dd><time datetime="{{ $off }}">{{ Figures::words($off) }}</time>@if (isset($names[$import->removal->removed_by])) by {{ $names[$import->removal->removed_by] }}@endif: {{ $import->removal->reason }}</dd></div>@endif
            </dl>
            @unless ($typed)
                <dl class="figure-rows short-table">
                    @foreach ($counts as [$words, $count])
                        <div><dt>{{ $words }}</dt><dd>{{ number_format($count) }}</dd></div>
                    @endforeach
                    <div class="total-fig"><dt>Lines in the file</dt><dd>{{ number_format($import->file_lines) }}</dd></div>
                </dl>
            @endunless
            <div class="cluster form-actions">
                {{-- Part B of the screens: "See them" becomes "Match them". --}}
                @if ($off === null)<a class="button primary" href="{{ route('bank.account', $account) }}">See them under {{ BankPages::account($account) }}</a>@endif
                @can('reconcile-bank')<a class="button secondary" href="{{ route('bank.import', ['account' => $account->id]) }}">Import another file</a>@endcan
                <a class="button secondary" href="{{ route('bank.imports') }}">All imports</a>
            </div>
        </section>
        <section class="panel" aria-labelledby="id-lines">
            <div class="panel-heading"><div><p class="eyebrow">{{ $typed ? 'As typed' : 'As the bank wrote them' }}</p><h2 id="id-lines">{{ $off === null ? 'The lines brought in' : 'The lines it had brought in' }}</h2></div></div>
            <table class="amount-table rtable money-lines">
                <caption class="visually-hidden">The lines of {{ $file }}</caption>
                <thead><tr><th scope="col">The bank's words</th><th scope="col">Date</th><th scope="col" class="num">Amount</th></tr></thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr><td class="lead">{{ BankPages::words($line) }}@if (($check = BankPages::checkBeside($line->check_number, BankPages::words($line))) !== null)<span class="m-sub">{{ $check }}</span>@endif</td><td data-label="Date"><time datetime="{{ Dates::plain($line->line_date) }}">{{ Figures::short(Dates::plain($line->line_date)) }}</time></td><td class="num" data-label="Amount">{{ Settling::plain($line->amount_minor) }}<span class="m-dir">{{ BankPages::direction($account, $line->amount_minor) }}</span></td></tr>
                    @endforeach
                </tbody>
            </table>
            @include('bank.partials.pager', ['what' => 'Lines', 'first' => $lines->firstItem(), 'last' => $lines->lastItem(), 'count' => $lines->total(), 'page' => $lines->currentPage(), 'pages' => $lines->lastPage(), 'address' => static fn (int $page): string => route('bank.imports.show', [$import, 'page' => $page])])
        </section>
        @can('reconcile-bank')
            @if ($off === null)
                <section class="panel" aria-labelledby="id-off">
                    <div class="panel-heading"><div><p class="eyebrow">What can happen next</p><h2 id="id-off">Correcting</h2></div></div>
                    <p>A wrong import is taken off whole, with a reason, while none of its lines is matched. A line itself is never changed.</p>
                    <div class="cluster form-actions"><a class="button secondary" href="{{ route('bank.imports.take-off', $import) }}">Take it off</a></div>
                </section>
            @endif
        @endcan
    </div>
@endsection
