{{--
    A document's receipts (mockups/books-0.8, BM146, BM159 to BM163): each with View, Download and
    Remove, those taken off, and the field that adds one.
      document  App\Models\Expense or App\Models\Transfer
      receipts  App\Http\Expenses\DocumentPages:
                  kept       list of receipt, kind, added, by, fault, view, remove
                  taken_off  list of name, on, by, reason
                  add        where a new one is sent
                  key        the form's request key
      problems  App\Http\Books\Problems: why one wasn't added
--}}
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Support\BooksIcons')
@php($faults = array_values(array_filter($receipts['kept'], static fn (array $row): bool => $row['fault'])))
<section class="panel" id="receipts" aria-labelledby="rc-{{ $document->id }}">
    <div class="panel-heading"><div><p class="eyebrow">Receipts</p><h2 id="rc-{{ $document->id }}">Kept with it</h2></div></div>
    @foreach ($faults as $row)
        <div class="notice danger" role="alert"><strong>The stored file of {{ $row['receipt']->name }} is missing or has changed.</strong> It no longer matches the fingerprint kept when it was added, for example after a restore from an incomplete backup or a change made outside Anvil Books. Anvil Books does not replace it: put the file back from a backup, then check every stored file with <code>php artisan anvil:documents:check</code>.</div>
    @endforeach
    @if ($receipts['kept'] === [])
        <p>No receipt yet.</p>
    @else
        <ul class="receipt-list">
            @foreach ($receipts['kept'] as $row)
                <li>
                    <span class="receipt-name">{{ BooksIcons::svg('clip') }}<span><strong>{{ $row['receipt']->name }}</strong><span class="receipt-meta">{{ $row['kind'] }}, {{ number_format($row['receipt']->size_bytes) }} bytes · added <time datetime="{{ $row['added'] }}">{{ Figures::words($row['added']) }}</time>@if ($row['by'] !== null) by {{ $row['by'] }}@endif @if ($row['fault']) · <strong>missing or changed</strong>@endif</span></span></span>
                    <span class="cluster">
                        @if ($row['fault'])
                            <span class="action-off">View and Download are off</span>
                        @else
                            <a class="button secondary small" href="{{ $row['view'] }}">View<span class="visually-hidden"> {{ $row['receipt']->name }}</span></a>
                            <a class="button secondary small" href="{{ $row['view'] }}?download=1">{{ Icon::svg('download') }}<span>Download<span class="visually-hidden"> {{ $row['receipt']->name }}</span></span></a>
                        @endif
                        @can('record-expenses')
                            <a class="button secondary small" href="{{ $row['remove'] }}">Remove<span class="visually-hidden"> {{ $row['receipt']->name }}</span></a>
                        @endcan
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($receipts['taken_off'] !== [])
        <h3 class="field-label">Taken off</h3>
        <ul class="defs">
            @foreach ($receipts['taken_off'] as $row)
                <li><strong>{{ $row['name'] }}</strong> was taken off on <time datetime="{{ $row['on'] }}">{{ Figures::words($row['on']) }}</time>@if ($row['by'] !== null) by {{ $row['by'] }}@endif{{ $row['reason'] === null ? '. No reason was given.' : ': '.$row['reason'] }}</li>
            @endforeach
        </ul>
    @endif
    @can('record-expenses')
        <form method="post" action="{{ $receipts['add'] }}" enctype="multipart/form-data" class="receipt-add" novalidate aria-label="Add a receipt">
            @csrf
            <input type="hidden" name="key" value="{{ $receipts['key'] }}">
            <div class="field"><label for="rc-file">Add a receipt</label><input type="file" id="rc-file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp" {!! $problems->attributesWithHelp('rc-file') !!}><p class="help" id="rc-file-help">A PDF, JPEG, PNG or WebP file, up to 10 MB; up to 10 receipts a document. A picture is drawn again before it is kept, so a phone photo's location and camera details are dropped. A file within a few kilobytes of 10 MB can be stopped by the limit on every upload, which counts the form around it.</p>@include('books.partials.field-error', ['id' => 'rc-file'])</div>
            <div class="cluster"><button type="submit" class="button secondary">Add the receipt</button></div>
        </form>
    @endcan
    <p class="stored-line">{{ Icon::svg('lock') }}<span>Each file is kept as it was added, named by its fingerprint, checked against it each time it is opened and carried by every backup. It opens as a file of its own, never inside a page of Anvil Books. Receipts are not encrypted by Anvil Books: the data folder's protection is the host's.</span></p>
</section>
