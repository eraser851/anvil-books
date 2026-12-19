@extends('anvil-ui::layouts.app')

{{--
    Opening balances from a CSV trial balance (OpeningController; mockups/books-0.6,
    opening-csv).
      read      what OpeningCsv::preview() gave: preview, lines, totals; or null before a file
      date      the start date as typed
      problems  App\Http\Books\Problems (the file itself, or what posting refused)
      sample    the file's text, to show as read, or null
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')
@use('App\Ledger\Reasons')

@section('title', 'Import a trial balance')
@section('heading', 'Accounts')

@section('content')
    <p class="page-lead">A trial balance from a CSV file: account code or name, debit, credit, and the contact for receivables and payables. Each row is matched to your chart before anything posts.</p>
    @include('books.accounts.tabs', ['current' => 'opening'])
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The opening entry wasn\'t posted.'])

        @if ($read !== null)
            @php
                $preview = $read['preview'];
                $refused = $preview->refused();
                $totals = $read['totals'];
            @endphp
            @if ($refused !== [])
                <div class="notice danger" role="alert"><strong>{{ count($refused) === 1 ? '1 row needs fixing.' : count($refused).' rows need fixing.' }}</strong> {{ $refused[0]->refusals[0]->sentence ?? '' }} Nothing posts until every row is matched.</div>
            @else
                <div class="notice success" role="status"><strong>Every row is matched.</strong> {{ $totals->isBalanced() ? 'The debits equal the credits: the opening entry is ready to post.' : $totals->sentence() }}</div>
                <form method="post" action="{{ route('opening.import.confirm') }}" class="panel" aria-label="Post the opening entry">
                    @csrf
                    <dl class="entry-facts"><div><dt>Start date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div><div><dt>Debits</dt><dd>{{ $totals->debits->plain() }}</dd></div><div><dt>Credits</dt><dd>{{ $totals->credits->plain() }}</dd></div></dl>
                    @include('books.opening.difference', ['choice' => 'fix'])
                    <div class="cluster form-actions"><button type="submit" class="button primary">Post the opening entry</button><a class="button secondary" href="{{ route('opening') }}">Cancel</a></div>
                </form>
            @endif
        @endif

        <form method="post" action="{{ route('opening.import.preview') }}" class="panel-inset cluster" enctype="multipart/form-data" aria-label="{{ $read === null ? 'Upload a trial balance' : 'Upload a corrected file' }}">
            @csrf
            <div class="field"><label for="ob-file">Trial balance file (CSV)</label><input type="file" id="ob-file" name="file" accept=".csv,text/csv" {!! $problems->attributes('ob-file') !!}>@include('books.partials.field-error', ['id' => 'ob-file'])</div>
            <div class="field"><label for="ob-start">Start date</label><input type="date" id="ob-start" name="date" value="{{ $date }}" {!! $problems->attributes('ob-start') !!}>@include('books.partials.field-error', ['id' => 'ob-start'])</div>
            <button type="submit" class="button {{ $read !== null && $read['preview']->refused() === [] ? 'secondary' : 'primary' }}">Upload and check</button>
            @if ($read === null)<a class="button secondary" href="{{ route('opening') }}">Cancel</a>@endif
        </form>

        @if ($read !== null)
            @php($matched = count($preview->rows) - count($refused))
            <section class="panel" aria-labelledby="csv-prev">
                <div class="panel-heading"><div><p class="eyebrow">Preview</p><h2 id="csv-prev">{{ Figures::count(count($preview->rows), 'row', 'rows') }} read, {{ $matched }} matched</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The rows of the trial balance file and what each matched</caption>
                    <thead><tr><th scope="col">Row</th><th scope="col">In the file</th><th scope="col">Matched to</th><th scope="col">Contact</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th><th scope="col">Result</th></tr></thead>
                    <tbody>
                        @foreach ($preview->rows as $row)
                            @php($amount = $row->values['amount'])
                            <tr @if ($row->isRefused()) class="bad-row" @endif>
                                <td data-label="Row">{{ $row->row }}</td>
                                <td data-label="In the file">{{ $row->cells['account'] ?? '' }}</td>
                                <td class="lead">{{ $row->values['account'] ?? 'No account matched' }}@if (($row->values['matched_by'] ?? null) === 'name') <span class="help">matched by name</span>@endif</td>
                                <td data-label="Contact" class="full inline-label">{{ $row->values['contact'] ?? ($row->cells['contact'] ?? '') }}</td>
                                <td class="num" data-label="Debit">{{ $amount instanceof Money && $amount->isPositive() ? $amount->plain() : '' }}</td>
                                <td class="num" data-label="Credit">{{ $amount instanceof Money && $amount->isNegative() ? $amount->plain() : '' }}</td>
                                <td class="full" data-label="Result">
                                    @if ($row->isRefused())
                                        <span class="chip off">Refused</span> @foreach ($row->refusals as $refusal)<span class="field-error">{{ $refusal->reason === Reasons::CONTACT_REQUIRED && $row->values['account'] !== null ? 'A line on '.$row->values['account'].' needs a contact.' : $refusal->sentence }}</span> @endforeach
                                    @else
                                        <span class="chip ok">Matched</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full" colspan="4">Totals in the file</td><td class="num" data-label="Debit">{{ $totals->debits->plain() }}</td><td class="num" data-label="Credit">{{ $totals->credits->plain() }}</td><td class="hide-phone"></td></tr></tfoot>
                </table>
            </section>
            @if ($sample !== null)
                <details class="panel"><summary>The file as read</summary><pre class="csv-sample">{{ mb_substr($sample, 0, 20000) }}</pre></details>
            @endif
        @endif
    </div>
@endsection
