@extends('anvil-ui::layouts.app')

{{--
    An invoice (InvoicesController@show; mockups/books-0.7: invoice-issued, invoice-part-paid,
    invoice-paid, invoice-overdue, invoice-void, invoice-written-off, invoice-carried-in,
    invoice-pdf-missing, invoice-issued-again): the document as issued, what has paid,
    credited or written it off, and its stored PDF with the message to copy.
      invoice          App\Models\Invoice
      contact          App\Models\Contact, or null
      row              its figures and status on the date (Receivables::invoicesOn)
      on               the date of the figures (today, or its issue date when later)
      lines            its lines (InvoiceLine), in order
      accounts         account id => LedgerAccount, for the lines
      applications     date, what, amount_minor, release, source
      void             App\Models\DocumentVoid, or null
      voidCredit       source, amount_minor: what each payment or credit had paid on it, now credit
      writeOff         the write-off that stands, or null; writeOffAccount its account
      entries          entry id => LedgerEntry (id, number): the invoice's, the void's, the write-off's
      inClosedBooks    whether it is dated on or before the lock date
      issuedBy         who issued it (or carried it in), or null
      pdfFault         null, "pdf_missing" or "pdf_changed"
      message          subject, body, text (an issued invoice), or null
      issued           number, entry, entry_id: issued just now, or null
      issuedAlready    the number, when a draft already issued was issued again, or null
      defaultTerms     the install's terms, in days
      actions          pay, apply, credit_note, void, write_off: each action's refusals on the date (empty
                       when it is allowed); null when the invoice is void or a write-off of it stands
      news             what was just recorded on it (invoicing.partials.news), or null
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Invoicing\InvoiceArithmetic')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')
@use('Illuminate\Support\Str')

@php
    $carriedIn = $invoice->kind === 'carried_in';
    $number = $invoice->number;
    $issueDate = Dates::plain((string) $invoice->issue_date);
    $dueDate = Dates::plain((string) $invoice->due_date);
    $chips = ['open' => 'chip accent', 'part_paid' => 'chip accent', 'overdue' => 'chip warn', 'paid' => 'chip ok', 'written_off' => 'chip off', 'void' => 'chip off'];
    $status = $row['status'] ?? 'open';
    $entry = $invoice->entry_id === null ? null : $entries->get($invoice->entry_id);
    $reversal = $void === null ? null : $entries->get($void->reversal_entry_id);
    $issuedOn = Clock::local($invoice->issued_at)->format('Y-m-d');
    $terms = $invoice->terms_days === null ? null : ((int) $invoice->terms_days === 0 ? 'Due on receipt' : 'Net '.$invoice->terms_days);
    $money = static fn (int $minor): string => ($minor < 0 ? Money::MINUS : '').Money::ofMinor($minor)->plain();
    $key = $carriedIn ? 'ci-'.$invoice->id : $number;
    $sentence = static fn (string $text): string => preg_match('/[.!?]$/', rtrim($text)) === 1 ? rtrim($text) : rtrim($text).'.';
@endphp

@section('title', $carriedIn ? 'Invoice '.$number : $number)
@section('eyebrow', 'Invoice')
@section('heading', $number)
@section('actions')
    <div class="chips">
        <span class="{{ $chips[$status] ?? 'chip' }}">{{ $row['status_label'] ?? 'Open' }}</span>
        @if ($reversal !== null)
            <span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $reversal->id) }}">{{ $reversal->number }}</a></span>
        @endif
        @if ($carriedIn)
            <span class="chip">Carried in</span>
        @elseif ($inClosedBooks)
            <span class="chip">In closed books</span>
        @endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('invoicing.partials.news')
        @if ($issued !== null)
            <div class="notice success" role="status"><strong>Issued as {{ $issued['number'] }}.</strong>@if ($issued['entry'] !== null) <a class="entry-no" href="{{ route('journal.entry', $issued['entry_id']) }}">{{ $issued['entry'] }}</a> posted it on <time datetime="{{ $issueDate }}">{{ Figures::words($issueDate) }}</time>, and its PDF is stored.@endif</div>
        @endif
        @if ($issuedAlready !== null)
            <div class="notice info" role="status"><strong>This draft was issued already, as {{ $issuedAlready }}.</strong> Nothing new was issued and no number was used: a second Issue (a double click, a page sent again) returns the first invoice.</div>
        @endif
        @if ($pdfFault !== null)
            <div class="notice danger" role="alert"><strong>The stored PDF of {{ $number }} is missing or has changed.</strong> Its file no longer matches the fingerprint kept when it was issued, for example after a restore from an incomplete backup or a change made outside Anvil Books. Anvil Books does not make a new one: put the file back from a backup, then check every stored document with <code>php artisan anvil:documents:check</code>.</div>
        @endif
        @if ($void !== null)
            @php
                $voidDate = Dates::plain((string) $void->void_date);
            @endphp
            <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $voidDate }}">{{ Figures::words($voidDate) }}</time>@if ($reversal !== null) by <a class="entry-no" href="{{ route('journal.entry', $reversal->id) }}">{{ $reversal->number }}</a>@endif:</strong> {{ $sentence($void->reason) }} {{ $number }} keeps its number and its stored PDF.@if ($inClosedBooks) Its date is in closed books, so the void is dated in open books: the closed months keep their figures, and the void lowers income in the month it is dated.@endif @foreach ($voidCredit as $credit) The {{ Money::ofMinor($credit['amount_minor'])->format() }} {{ lcfirst($credit['source']) }} had paid on it became {{ $invoice->bill_to_name }}'s credit.@endforeach</div>
        @endif
        @if ($writeOff !== null)
            @php
                $writeOffDate = Dates::plain((string) $writeOff->write_off_date);
                $writeOffEntry = $entries->get($writeOff->entry_id);
            @endphp
            <div class="notice warning" role="status" id="written-off"><strong>Written off on <time datetime="{{ $writeOffDate }}">{{ Figures::words($writeOffDate) }}</time>@if ($writeOffEntry !== null) by <a class="entry-no" href="{{ route('journal.entry', $writeOffEntry->id) }}">{{ $writeOffEntry->number }}</a>@endif</strong>@if ($writeOffAccount !== null) to {{ $writeOffAccount->code }} {{ $writeOffAccount->name }}@endif: {{ $sentence($writeOff->reason) }}@if ((int) $invoice->tax_minor !== 0) The {{ Money::ofMinor((int) $invoice->tax_minor)->format() }} of sales tax on it stays as charged.@endif</div>
        @endif

        <section class="panel" aria-labelledby="facts-{{ $key }}">
            <h2 id="facts-{{ $key }}" class="visually-hidden">About {{ $number }}</h2>
            <dl class="entry-facts">
                <div><dt>Customer</dt><dd>@if ($contact !== null)<a href="{{ route('sales.customer', $contact) }}">{{ $invoice->bill_to_name }}</a>@else{{ $invoice->bill_to_name }}@endif</dd></div>
                @if ($carriedIn)
                    <div><dt>Old number</dt><dd>{{ $number }}</dd></div>
                @endif
                <div><dt>Issue date</dt><dd><time datetime="{{ $issueDate }}">{{ Figures::words($issueDate) }}</time></dd></div>
                <div><dt>Due date</dt><dd><time datetime="{{ $dueDate }}">{{ Figures::words($dueDate) }}</time></dd></div>
                @if ($carriedIn)
                    <div><dt>Carried in</dt><dd><time datetime="{{ $issuedOn }}">{{ Figures::words($issuedOn) }}</time>@if ($issuedBy !== null) by {{ $issuedBy }}@endif</dd></div>
                @else
                    @if ($terms !== null)
                        <div><dt>Terms</dt><dd>{{ $terms }}</dd></div>
                    @endif
                    @if ($entry !== null)
                        <div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry->id) }}">{{ $entry->number }}</a></dd></div>
                    @endif
                    @include('recurring.partials.made-from', ['document' => $invoice])
                    <div><dt>Issued</dt><dd><time datetime="{{ $issuedOn }}">{{ Figures::words($issuedOn) }}</time>@if ($issuedBy !== null) by {{ $issuedBy }}@endif</dd></div>
                @endif
            </dl>

            @if ($carriedIn)
                <dl class="figure-rows doc-totals">
                    <div class="total-fig"><dt>Amount carried in</dt><dd>{{ $money((int) $invoice->total_minor) }}</dd></div>
                    <div class="total-fig"><dt>Open balance on <time datetime="{{ $on }}">{{ Figures::words($on) }}</time></dt><dd>{{ $money((int) ($row['open_minor'] ?? 0)) }}</dd></div>
                </dl>
                <p class="final-line">{{ Icon::svg('lock') }}<span>A carried-in invoice is from the old books: it posted nothing here, has no lines and no PDF in Anvil Books, and is never changed.</span></p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The lines of {{ $number }}</caption>
                    <thead><tr><th scope="col">Description</th><th scope="col">Account</th><th scope="col">Taxable</th><th scope="col" class="num">Quantity</th><th scope="col" class="num">Unit price</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            @php($account = $accounts->get($line->account_id))
                            <tr>
                                <td class="lead">{{ $line->description }}</td>
                                <td data-label="Account">@if ($account !== null)<span class="code">{{ $account->code }}</span> {{ $account->name }}@endif</td>
                                <td data-label="Taxable">{{ $line->taxable ? 'Taxable' : 'Not taxable' }}</td>
                                <td class="num" data-label="Quantity"><span class="qty">{{ InvoiceArithmetic::quantityText((string) $line->quantity) }}</span></td>
                                <td class="num" data-label="Unit price">{{ $money((int) $line->unit_price_minor) }}</td>
                                <td class="num main-amount" data-label="Amount">{{ $money((int) $line->amount_minor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @include('invoicing.partials.doc-totals', [
                    'subtotal' => (int) $invoice->subtotal_minor,
                    'taxBase' => (int) $invoice->taxable_minor,
                    'tax' => (int) $invoice->tax_minor,
                    'total' => (int) $invoice->total_minor,
                    'rate' => $invoice->tax_rate_millionths === null ? null : (int) $invoice->tax_rate_millionths,
                    'exempt' => (bool) $invoice->tax_exempt,
                    'exemptSales' => (int) $invoice->exempt_minor,
                    'customer' => $invoice->bill_to_name,
                    'open' => ['date' => $on, 'minor' => (int) ($row['open_minor'] ?? 0)],
                ])
                @if ($invoice->tax_exempt && $invoice->tax_exempt_note !== null && $invoice->tax_exempt_note !== '')
                    <p class="lock-line">{{ Icon::svg('info') }}<span><strong>Tax-exempt.</strong> {{ rtrim(trim((string) $invoice->tax_exempt_note), '.') }}. Printed on the invoice.</span></p>
                @endif
                <p class="final-line">{{ Icon::svg('lock') }}<span>Issued invoices are final: nothing changes them. A mistake is corrected by a void, or a change after the fact by a credit note.</span></p>
            @endif
        </section>

        <section class="panel" aria-labelledby="paid-{{ $key }}">
            <div class="panel-heading"><div><h2 id="paid-{{ $key }}">Paid, credited and written off</h2></div></div>
            @if ($applications === [])
                <p>Nothing paid, credited or written off yet.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">What has paid, credited or written off {{ $number }}</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">What</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($applications as $application)
                            <tr>
                                <td data-label="Date"><time datetime="{{ $application['date'] }}">{{ Figures::short($application['date']) }}</time></td>
                                <td class="lead">@if ($application['link'] !== null && $application['link']['name'] !== '' && str_contains($application['what'], $application['link']['name'])){{ Str::before($application['what'], $application['link']['name']) }}<a href="{{ $application['link']['url'] }}">{{ $application['link']['name'] }}</a>{{ Str::after($application['what'], $application['link']['name']) }}@else{{ $application['what'] }}@endif</td>
                                <td class="num main-amount" data-label="Amount">{{ $application['amount_minor'] < 0 ? '('.Money::ofMinor(-$application['amount_minor'])->plain().')' : Money::ofMinor($application['amount_minor'])->plain() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if (in_array(true, array_column($applications, 'release'), true))
                    <p class="sign-rule">An amount in brackets was released: it no longer counts against {{ $number }}.</p>
                @endif
            @endif
        </section>

        @include('invoicing.invoices.actions')

        @if (! $carriedIn)
            <section class="panel" aria-labelledby="pdf-{{ $key }}">
                <div class="panel-heading"><div><h2 id="pdf-{{ $key }}">The PDF and a message</h2></div></div>
                @if ($pdfFault !== null)
                    <p class="disabled-note">Download and Print are off until the stored file is put back.</p>
                @else
                    <div class="cluster"><a class="button secondary" href="{{ route('sales.invoice.pdf', ['invoice' => $invoice, 'download' => 1]) }}">{{ Icon::svg('download') }}<span>Download PDF</span></a><a class="button secondary" href="{{ route('sales.invoice.pdf', $invoice) }}">{{ BooksIcons::svg('print') }}<span>Print</span></a></div>
                    @if ($message !== null)
                        <details class="copy-message"><summary>Copy message</summary>
                            <div class="message-copy">
                                <label for="msg-{{ $key }}">A subject and a message, ready to paste into your own email with the PDF</label>
                                <textarea id="msg-{{ $key }}" rows="9" readonly>{{ $message['text'] }}</textarea>
                            </div>
                        </details>
                    @endif
                    <p class="stored-line">{{ Icon::svg('lock') }}<span>Stored on <time datetime="{{ $issuedOn }}">{{ Figures::words($issuedOn) }}</time>, when it was issued, and checked against its fingerprint each time it is opened. It is never made again: a later logo or address changes only invoices issued after it.@if ($void !== null) The stored PDF is unchanged by the void; this page marks it void.@endif</span></p>
                @endif
            </section>
        @endif
    </div>
@endsection
