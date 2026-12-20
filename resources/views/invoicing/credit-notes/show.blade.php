@extends('anvil-ui::layouts.app')

{{--
    A credit note (CreditNotesController@show; mockups/books-0.7, credit-note), or a carried-in
    credit (not drawn: the same page without lines, entry or PDF, NOTES.md section 5).
      note          App\Models\CreditNote; carriedIn: whether it is a carried-in credit
      inClosedBooks whether its date is on or before the date the books are closed through
      contact       App\Models\Contact, or null; invoice: the invoice it names, or null
      lines         its lines, in order; accounts: account id => LedgerAccount
      entry         its entry (id, number), or null; reversal: its void's entry, or null
      void          App\Models\DocumentVoid, or null
      rows          date, name, url, what, amount_minor: where its credit went
      on            the date of the figures; applied, refunded, left: its credit on it
      pdfFault      null, "pdf_missing" or "pdf_changed"
      issuedBy      who issued (or carried it in), or null
      voidRefusals  why it can't be voided on the date (empty when it can)
      news          what was just recorded (invoicing.partials.news), or null
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Invoicing\InvoiceArithmetic')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')

@php
    $number = $note->number;
    $date = Dates::plain((string) $note->credit_date);
    $issuedOn = Clock::local($note->issued_at)->format('Y-m-d');
    $sentence = static fn (string $text): string => preg_match('/[.!?]$/', rtrim($text)) === 1 ? rtrim($text) : rtrim($text).'.';
    $title = $carriedIn ? 'Carried-in credit '.$number : $number;
@endphp

@section('title', $title)
@section('eyebrow', $carriedIn ? 'Carried-in credit' : 'Credit note')
@section('heading', $number)
@section('actions')
    <div class="chips">
        @if ($void !== null)
            <span class="chip off">Void</span>
            @if ($reversal !== null)<span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $reversal->id) }}">{{ $reversal->number }}</a></span>@endif
        @elseif ($left > 0)
            <span class="chip accent">Credit left</span>
        @else
            <span class="chip ok">Applied</span>
        @endif
        @if ($carriedIn)<span class="chip">Carried in</span>@elseif ($inClosedBooks)<span class="chip">In closed books</span>@endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('invoicing.partials.news')
        @if ($pdfFault !== null)
            <div class="notice danger" role="alert"><strong>The stored PDF of {{ $number }} is missing or has changed.</strong> Its file no longer matches the fingerprint kept when it was issued, for example after a restore from an incomplete backup or a change made outside Anvil Books. Anvil Books does not make a new one: put the file back from a backup, then check every stored document with <code>php artisan anvil:documents:check</code>.</div>
        @endif
        @if ($void !== null)
            @php($voidDate = Dates::plain((string) $void->void_date))
            <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $voidDate }}">{{ Figures::words($voidDate) }}</time>@if ($reversal !== null) by <a class="entry-no" href="{{ route('journal.entry', $reversal->id) }}">{{ $reversal->number }}</a>@endif:</strong> {{ $sentence($void->reason) }} {{ $number }} keeps its number and its stored PDF.</div>
        @endif

        <section class="panel" aria-labelledby="facts-cn">
            <h2 id="facts-cn" class="visually-hidden">About {{ $number }}</h2>
            <dl class="entry-facts">
                <div><dt>Customer</dt><dd>@if ($contact !== null)<a href="{{ route('sales.customer', $contact) }}">{{ $note->bill_to_name }}</a>@else{{ $note->bill_to_name }}@endif</dd></div>
                @if ($invoice !== null)<div><dt>On invoice</dt><dd><a class="entry-no" href="{{ route('sales.invoice', $invoice) }}">{{ $invoice->number }}</a></dd></div>@endif
                <div><dt>Date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                @if ($note->reason !== null && $note->reason !== '')<div><dt>Reason</dt><dd>{{ $note->reason }}</dd></div>@endif
                @if ($entry !== null)<div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry->id) }}">{{ $entry->number }}</a></dd></div>@endif
                <div><dt>{{ $carriedIn ? 'Carried in' : 'Issued' }}</dt><dd><time datetime="{{ $issuedOn }}">{{ Figures::words($issuedOn) }}</time>@if ($issuedBy !== null) by {{ $issuedBy }}@endif</dd></div>
            </dl>
            @if ($carriedIn)
                <dl class="figure-rows doc-totals"><div class="total-fig"><dt>Credit carried in</dt><dd>{{ Settling::plain((int) $note->total_minor) }}</dd></div></dl>
                <p class="final-line">{{ Icon::svg('lock') }}<span>A carried-in credit is from the old books: it posted nothing here, has no lines and no PDF in Anvil, and is never changed. It pays invoices as any credit does.</span></p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The lines of {{ $number }}</caption>
                    <thead><tr><th scope="col">Description</th><th scope="col">Account</th><th scope="col">Taxable</th><th scope="col" class="num">Quantity</th><th scope="col" class="num">Unit price</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            @php($account = $accounts->get($line->account_id))
                            <tr><td class="lead">{{ $line->description }}</td><td data-label="Account">@if ($account !== null)<span class="code">{{ $account->code }}</span> {{ $account->name }}@endif</td><td data-label="Taxable">{{ $line->taxable ? 'Taxable' : 'Not taxable' }}</td><td class="num" data-label="Quantity"><span class="qty">{{ InvoiceArithmetic::quantityText((string) $line->quantity) }}</span></td><td class="num" data-label="Unit price">{{ Settling::plain((int) $line->unit_price_minor) }}</td><td class="num" data-label="Amount">{{ Settling::plain((int) $line->amount_minor) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <dl class="figure-rows doc-totals">
                    <div><dt>Subtotal</dt><dd>{{ Settling::plain((int) $note->subtotal_minor) }}</dd></div>
                    @if ((int) $note->tax_minor !== 0 && $note->tax_rate_millionths !== null)
                        <div><dt>Sales tax <span class="rate">{{ InvoiceArithmetic::percent((int) $note->tax_rate_millionths) }}%</span> on {{ Settling::words((int) $note->taxable_minor) }}, the invoice's rate</dt><dd>{{ Settling::plain((int) $note->tax_minor) }}</dd></div>
                    @else
                        <div class="note-fig"><dt>Sales tax: none</dt><dd>0.00</dd></div>
                    @endif
                    <div class="total-fig"><dt>Total credit</dt><dd>{{ Settling::plain((int) $note->total_minor) }}</dd></div>
                </dl>
                <p class="final-line">{{ Icon::svg('lock') }}<span>Issued credit notes are final. A mistake is corrected by voiding it.</span></p>
            @endif
        </section>

        <section class="panel" aria-labelledby="cn-applied">
            <div class="panel-heading"><div><p class="eyebrow">Applied</p><h2 id="cn-applied">Where the credit went</h2></div></div>
            @if ($rows === [])
                <p>Nothing applied yet: all of it is {{ $note->bill_to_name }}'s credit.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Where {{ $number }} was applied</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Invoice</th><th scope="col">What</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr><td data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td><td class="lead"><a class="entry-no" href="{{ $row['url'] }}">{{ $row['name'] }}</a></td><td data-label="What">{{ $row['what'] }}</td><td class="num" data-label="Amount">{{ $row['amount_minor'] < 0 ? '('.Settling::plain(-$row['amount_minor']).')' : Settling::plain($row['amount_minor']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <dl class="figure-rows doc-totals">
                <div><dt>Applied to invoices</dt><dd>{{ Settling::plain($applied) }}</dd></div>
                @if ($refunded !== 0)<div><dt>Refunded</dt><dd>{{ Settling::plain($refunded) }}</dd></div>@endif
                <div class="total-fig"><dt>{{ $void === null ? 'Left as credit' : 'Credit after the void' }}</dt><dd>{{ Settling::plain($left) }}</dd></div>
            </dl>
            <p class="sign-rule">On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>. @if (! $carriedIn)Applied to its invoice at once, up to the invoice's open balance; anything over is the customer's credit. @endif An amount in brackets was released.</p>
        </section>

        @if (! $carriedIn)
            <section class="panel" aria-labelledby="cn-pdf">
                <div class="panel-heading"><div><p class="eyebrow">The PDF</p><h2 id="cn-pdf">Download or print</h2></div></div>
                @if ($pdfFault !== null)
                    <p class="disabled-note">Download and Print are off until the stored file is put back.</p>
                @else
                    <div class="cluster"><a class="button secondary" href="{{ route('sales.credit-note.pdf', ['creditNote' => $note->id, 'download' => 1]) }}">{{ Icon::svg('download') }}<span>Download PDF</span></a><a class="button secondary" href="{{ route('sales.credit-note.pdf', $note) }}">{{ BooksIcons::svg('print') }}<span>Print</span></a></div>
                    <p class="stored-line">{{ Icon::svg('lock') }}<span>Stored on <time datetime="{{ $issuedOn }}">{{ Figures::words($issuedOn) }}</time>, when it was issued, and checked against its fingerprint each time it is opened. It is never made again.@if ($void !== null) The stored PDF is unchanged by the void; this page marks it void.@endif</span></p>
                @endif
            </section>
        @endif

        @can('manage-sales')
            @if ($void === null)
                <section class="panel" aria-labelledby="cn-void">
                    <div class="panel-heading"><div><p class="eyebrow">Correcting it</p><h2 id="cn-void">Void</h2></div></div>
                    @if ($voidRefusals === [])
                        <div class="cluster"><a class="button secondary" href="{{ route('sales.credit-note.void', $note) }}">Void {{ $number }}</a></div>
                    @endif
                    @if ($invoice !== null)
                        <p class="disabled-note">Voiding it turns its entry around and takes its credit off {{ $invoice->number }}, which is then owed again in part. {{ $invoice->number }} can be voided only after it.</p>
                    @endif
                    @if ($voidRefusals !== [])
                        <p class="disabled-note">Void is not available: {{ implode(' ', array_map(static fn ($refusal): string => $refusal->sentence, $voidRefusals)) }}</p>
                    @endif
                </section>
            @endif
        @endcan
    </div>
@endsection
