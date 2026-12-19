@extends('anvil-ui::layouts.app')

{{--
    Importing a chart from a CSV file (ChartImportController; mockups/books-0.6, chart-import).
      preview   App\Csv\ImportPreview, or null before a file is read
      problems  App\Http\Books\Problems (the file itself)
--}}

@use('App\Http\Books\Figures')
@use('App\Ledger\Chart')

@section('title', 'Import a chart')
@section('eyebrow', 'Accounts')
@section('heading', 'Import a chart')

@section('content')
    <p class="page-lead">A CSV file with one account per row: code, name, type and subtype. Nothing is added until every row is ready.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The file wasn\'t read.'])

        @if ($preview !== null)
            @php
                $refused = $preview->refused();
                $ready = count($preview->ready());
                $unchanged = count($preview->unchanged());
            @endphp
            @if ($refused !== [])
                @php($firstRefused = $refused[0])
                <div class="notice danger" role="alert"><strong>{{ count($refused) === 1 ? '1 row needs fixing.' : count($refused).' rows need fixing.' }}</strong> Row {{ $firstRefused->row }}: {{ $firstRefused->refusals[0]->sentence ?? '' }} Correct the file and upload it again; the other {{ Figures::count(count($preview->rows) - count($refused), 'row is', 'rows are') }} ready.</div>
            @elseif ($ready === 0)
                <div class="notice info" role="status"><strong>Every account in the file is in the chart already.</strong> Importing it adds nothing.</div>
            @else
                <div class="notice success" role="status"><strong>Every row is ready.</strong> {{ Figures::count($ready, 'account is', 'accounts are') }} added when you import the file{{ $unchanged > 0 ? '; '.Figures::count($unchanged, 'row is', 'rows are').' in the chart already' : '' }}.</div>
                <form method="post" action="{{ route('accounts.import.confirm') }}" class="panel-inset cluster" aria-label="Import the file">
                    @csrf
                    <button type="submit" class="button primary">Add {{ Figures::count($ready, 'account', 'accounts') }}</button>
                    <a class="button secondary" href="{{ route('accounts') }}">Cancel</a>
                </form>
            @endif
        @endif

        <form method="post" action="{{ route('accounts.import.preview') }}" class="panel-inset cluster" enctype="multipart/form-data" aria-label="{{ $preview === null ? 'Upload a chart file' : 'Upload a corrected file' }}">
            @csrf
            <div class="field"><label for="chart-file">Chart file (CSV)</label><input type="file" id="chart-file" name="file" accept=".csv,text/csv" {!! $problems->attributes('chart-file') !!}>@include('books.partials.field-error', ['id' => 'chart-file'])</div>
            <button type="submit" class="button {{ $preview !== null && $preview->refused() === [] ? 'secondary' : 'primary' }}">Upload and check</button>
            <a class="button secondary" href="{{ route('accounts') }}">Cancel</a>
        </form>

        @if ($preview !== null)
            <section class="panel" aria-labelledby="ci-prev">
                <div class="panel-heading"><div><p class="eyebrow">Preview</p><h2 id="ci-prev">{{ Figures::count(count($preview->rows), 'row', 'rows') }} read</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The rows of the chart file</caption>
                    <thead><tr><th scope="col">Row</th><th scope="col">Account</th><th scope="col">Type</th><th scope="col">Subtype</th><th scope="col">Result</th></tr></thead>
                    <tbody>
                        @foreach ($preview->rows as $row)
                            <tr @if ($row->isRefused()) class="bad-row" @endif>
                                <td data-label="Row">{{ $row->row }}</td>
                                <td class="lead"><span class="code">{{ $row->values['code'] ?? '' }}</span> {{ $row->values['name'] ?? '' }}</td>
                                <td data-label="Type">{{ Chart::TYPE_LABELS[$row->values['type'] ?? ''] ?? ($row->cells['type'] ?? '') }}</td>
                                <td data-label="Subtype">{{ mb_strtolower(trim($row->cells['subtype'] ?? '')) }}</td>
                                <td class="full" data-label="Result">
                                    @if ($row->isRefused())
                                        <span class="chip off">Refused</span> @foreach ($row->refusals as $refusal)<span class="field-error">{{ $refusal->sentence }}</span> @endforeach
                                    @elseif ($row->unchanged)
                                        <span class="chip">In the chart already</span>
                                    @else
                                        <span class="chip ok">Ready</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif

        <p class="sign-rule">The columns are code, name, type and subtype; counts down, role, description and retired on may follow. <a href="{{ route('accounts.export') }}">Download the chart you have</a> as a CSV file to see the shape.</p>
    </div>
@endsection
