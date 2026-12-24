{{--
    A CSV file's first lines, put together again from its cells; a long number is shown by its last four.
      csv   Anvil\Platform\Statements\Csv\CsvReading
      note  a sentence under them, or null (optional)
--}}
@use('App\Banking\BankWords')
@php
    $sampleRows = $csv->columns->hasHeadings ? [$csv->columns->headings, ...array_values($csv->firstRows)] : array_values($csv->firstRows);
    $sample = implode("\n", array_map(static fn (array $row): string => implode($csv->delimiter, array_map(static fn (string $cell): string => BankWords::shown($cell), $row)), $sampleRows));
@endphp
<section class="panel" aria-labelledby="c-raw">
    <div class="panel-heading"><div><p class="eyebrow">The file</p><h2 id="c-raw">Its first lines, as they are</h2></div></div>
    <pre class="csv-sample" tabindex="0" role="region" aria-label="The file's first lines">{{ $sample }}</pre>
    @if (($note ?? null) !== null)<p class="help facts-note">{{ $note }}</p>@endif
</section>
