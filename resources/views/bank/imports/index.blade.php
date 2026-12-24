@extends('anvil-ui::layouts.app')

{{--
    The imports, the newest first (ImportsController@index; mockups/books-0.9, imports). One taken off stays, marked.
      imports  a page of App\Models\BankImport, with account and removal
--}}

@use('Anvil\Core\Clock')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@section('title', 'Imports')
@section('heading', 'Bank')
@section('actions')
    @can('reconcile-bank')
        <a class="button primary" href="{{ route('bank.import') }}">Import a file</a>
        <a class="button secondary" href="{{ route('bank.lines.create') }}">Type a line</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">Every file brought in and every line typed, the newest first.</p>
    @include('bank.partials.tabs', ['current' => 'bank.imports'])
    <div class="stack-lg bank">
        @include('bank.partials.news')
        <section class="panel" aria-labelledby="im-h">
            <div class="panel-heading"><div><h2 id="im-h">Imports</h2></div></div>
            @if ($imports->isEmpty())
                <p>Nothing has been brought in yet. A file in which no line came in is not listed.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Imports, the newest first</caption>
                    <thead><tr><th scope="col">File</th><th scope="col">Account</th><th scope="col">Lines dated</th><th scope="col">Imported</th><th scope="col" class="num">Came in</th><th scope="col" class="num">Left out</th>@can('reconcile-bank')<th scope="col"><span class="visually-hidden">Take off</span></th>@endcan</tr></thead>
                    <tbody>
                        @foreach ($imports as $import)
                            @php
                                [$first, $last] = [Dates::plain($import->first_date), Dates::plain($import->last_date)];
                                $on = Clock::local($import->imported_at)->format('Y-m-d');
                                $file = BankPages::importName($import);
                            @endphp
                            <tr>
                                <td class="lead"><a href="{{ route('bank.imports.show', $import) }}">{{ $file }}<span class="visually-hidden">, {{ BankPages::account($import->account) }}, {{ Figures::words($first) }}</span></a>@if ($import->removal !== null)<div class="chips"><span class="chip off">Taken off</span></div>@endif</td>
                                <td class="full" data-label="Account">{{ BankPages::account($import->account) }}</td>
                                <td class="full" data-label="Lines dated"><time datetime="{{ $first }}">{{ Figures::short($first) }}</time>@if ($last !== $first) to <time datetime="{{ $last }}">{{ Figures::short($last) }}</time>@endif</td>
                                <td class="full" data-label="Imported"><time datetime="{{ $on }}">{{ Figures::short($on) }}</time></td>
                                <td class="num" data-label="Came in">{{ number_format($import->new_count) }}</td>
                                <td class="num" data-label="Left out">{{ number_format($import->file_lines - $import->new_count) }}</td>
                                @can('reconcile-bank')<td class="act">@if ($import->removal === null)<a href="{{ route('bank.imports.take-off', $import) }}">Take off<span class="visually-hidden"> {{ $file }}, {{ BankPages::account($import->account) }}, {{ Figures::words($first) }}</span></a>@endif</td>@endcan
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @include('bank.partials.pager', ['what' => 'Imports', 'first' => $imports->firstItem(), 'last' => $imports->lastItem(), 'count' => $imports->total(), 'page' => $imports->currentPage(), 'pages' => $imports->lastPage(), 'address' => static fn (int $page): string => route('bank.imports', ['page' => $page])])
            @endif
            <p class="sign-rule">A wrong import is taken off whole, with a reason, while none of its lines is matched. A line itself is never changed: it is what the bank wrote.</p>
        </section>
    </div>
@endsection
