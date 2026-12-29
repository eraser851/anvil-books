@extends('anvil-ui::layouts.app')

{{--
    An estimate (EstimatesController@show; mockups/books-0.13: estimate-issued, estimate-replaced,
    estimate-out-of-date, estimate-part-invoiced, estimate-void-invoice): the offer as issued, what of
    it is invoiced and left, what can happen next, and its stored PDF with the message to copy.
    Making an invoice of it has no page yet, so nothing here leads there.
      estimate       App\Models\Estimate
      reading        App\Estimates\EstimateReading: its state, its lines and where each went
      contact        App\Models\Contact, or null
      accounts       account id => LedgerAccount, for the lines
      replaces       App\Models\Estimate it replaced, or null
      answers        its answers (EstimateAnswer), in the order recorded; the last one counts
      people         user id => name: who issued it and who recorded each answer
      pdfFault       null, "pdf_missing" or "pdf_changed"
      message        subject, body, text
      issued         the number, issued just now, or null
      issuedAlready  the number, when a draft already issued was issued again, or null
      answered       id, again: the answer just recorded, or null
      replaceKey     the form key of the Replace button
      problems       App\Http\Books\Problems: why it was not replaced, when that was asked
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Estimates\EstimateState')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Invoicing\InvoiceArithmetic')
@use('App\Invoicing\InvoicePdfs')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')

@php
    $number = $estimate->number;
    $replacedBy = $reading->replacedBy;
    $replaced = $replacedBy !== null;
    $date = Dates::plain((string) $estimate->estimate_date);
    $goodUntil = $estimate->good_until === null ? null : Dates::plain((string) $estimate->good_until);
    $issuedOn = Clock::local($estimate->issued_at)->format('Y-m-d');
    $issuedBy = $people[$estimate->issued_by] ?? null;
    $chip = match ($reading->state) {
        EstimateState::Open => 'chip accent',
        EstimateState::Accepted => 'chip ok',
        EstimateState::OutOfDate => 'chip warn',
        default => 'chip off',
    };
    $answerDate = static fn ($answer): string => Dates::plain((string) $answer->answer_date);
    $justAnswered = $answered === null ? null : $answers->firstWhere('id', $answered['id']);
@endphp

@section('title', $number)
@section('eyebrow', 'Estimate')
@section('heading', $number)
@section('actions')
    <div class="chips"><span class="{{ $chip }}">{{ ucfirst($reading->words()) }}</span></div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => $number.' wasn\'t replaced.'])
        @if ($issued !== null)
            <div class="notice success" role="status"><strong>Issued as {{ $issued }}.</strong> Its PDF is stored.@if ($replaces !== null) {{ $replaces->number }} now reads replaced by {{ $number }}.@endif</div>
        @endif
        @if ($issuedAlready !== null)
            <div class="notice info" role="status"><strong>This draft was issued already, as {{ $issuedAlready }}.</strong> Nothing new was issued and no number was used: a second Issue (a double click, a page sent again) returns the first estimate.</div>
        @endif
        @if ($justAnswered !== null)
            @if ($answered['again'])
                <div class="notice info" role="status"><strong>This form was sent already.</strong> The answer was recorded once; nothing new was recorded.</div>
            @else
                <div class="notice success" role="status"><strong>Recorded: {{ $justAnswered->answer }} on <time datetime="{{ $answerDate($justAnswered) }}">{{ Figures::words($answerDate($justAnswered)) }}</time>.</strong></div>
            @endif
        @endif
        @if ($pdfFault !== null)
            <div class="notice danger" role="alert"><strong>The stored PDF of {{ $number }} is missing or has changed.</strong> Its file no longer matches the fingerprint kept when it was issued, for example after a restore from an incomplete backup or a change made outside Anvil Books. Anvil Books does not make a new one: put the file back from a backup, then check every stored document with <code>php artisan anvil:documents:check</code>.</div>
        @endif
        @if ($replaced)
            @php($replacedOn = Clock::local($replacedBy->issued_at)->format('Y-m-d'))
            <div class="notice warning" role="status"><strong>Replaced by <a class="entry-no" href="{{ route('sales.estimates.show', $replacedBy) }}">{{ $replacedBy->number }}</a> on <time datetime="{{ $replacedOn }}">{{ Figures::words($replacedOn) }}</time>.</strong> It takes no answer and no invoice any more: use {{ $replacedBy->number }}. It keeps its number and its stored PDF.</div>
        @endif
        @if ($reading->state === EstimateState::OutOfDate)
            <div class="notice warning" role="status"><strong>Out of date since <time datetime="{{ $reading->outOfDateSince() }}">{{ Figures::words($reading->outOfDateSince()) }}</time>.</strong> It was good until {{ Figures::words($goodUntil) }} and no answer is recorded. It can still be accepted: record the answer{{ $reading->mayBeReplaced() ? ', or replace it with a new offer' : '' }}.</div>
        @endif

        <section class="panel" aria-labelledby="facts">
            <h2 id="facts" class="visually-hidden">About {{ $number }}</h2>
            <div class="stack-lg">
                <dl class="entry-facts">
                    <div><dt>For</dt><dd>@if ($contact !== null)<a href="{{ $contact->is_customer ? route('sales.customer', $contact) : route('contacts.show', $contact) }}">{{ $estimate->to_name }}</a>@if (! $contact->is_customer) <span class="doc-ref">Not a customer yet</span>@endif @else{{ $estimate->to_name }}@endif</dd></div>
                    <div><dt>Estimate date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                    <div><dt>Good until</dt><dd>@if ($goodUntil !== null)<time datetime="{{ $goodUntil }}">{{ Figures::words($goodUntil) }}</time>@else Not given @endif</dd></div>
                    <div><dt>Issued</dt><dd><time datetime="{{ $issuedOn }}">{{ Figures::words($issuedOn) }}</time>@if ($issuedBy !== null) by {{ $issuedBy }}@endif</dd></div>
                    @if ($reading->answer !== null)
                        <div><dt>Answer</dt><dd>{{ ucfirst($reading->answer->answer) }} on <time datetime="{{ $answerDate($reading->answer) }}">{{ Figures::words($answerDate($reading->answer)) }}</time>@if ($reading->answer->note !== null) <span class="doc-ref">{{ $reading->answer->note }}</span>@endif</dd></div>
                    @endif
                    @if ($replaces !== null)
                        <div><dt>Replaces</dt><dd><a class="entry-no" href="{{ route('sales.estimates.show', $replaces) }}">{{ $replaces->number }}</a></dd></div>
                    @endif
                    @if ($replaced)
                        <div><dt>Replaced by</dt><dd><a class="entry-no" href="{{ route('sales.estimates.show', $replacedBy) }}">{{ $replacedBy->number }}</a></dd></div>
                    @endif
                </dl>
                @if ($estimate->introduction !== null)
                    <p>{{ $estimate->introduction }}</p>
                @endif
                <div>
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">The lines of {{ $number }}</caption>
                        <thead><tr><th scope="col">Description</th><th scope="col">Account</th><th scope="col">Taxable</th><th scope="col" class="num">Quantity</th><th scope="col" class="num">Unit price</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($reading->lines as $read)
                                @php($line = $read->line)
                                @php($account = $accounts->get($line->account_id))
                                <tr>
                                    <td class="lead">{{ $line->description }}</td>
                                    <td data-label="Account">@if ($account !== null)<span class="code">{{ $account->code }}</span> {{ $account->name }}@endif</td>
                                    <td data-label="Taxable">{{ $line->taxable ? 'Taxable' : 'Not taxable' }}</td>
                                    <td class="num" data-label="Quantity"><span class="qty">{{ InvoiceArithmetic::quantityText((string) $line->quantity) }}</span></td>
                                    <td class="num" data-label="Unit price">{{ Settling::plain($line->unit_price_minor) }}</td>
                                    <td class="num main-amount" data-label="Amount">{{ Settling::plain($line->amount_minor) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @include('invoicing.partials.doc-totals', [
                        'subtotal' => $estimate->subtotal_minor,
                        'taxBase' => $estimate->taxable_minor,
                        'tax' => $estimate->tax_minor,
                        'total' => $estimate->total_minor,
                        'rate' => $estimate->tax_rate_millionths,
                        'exempt' => $estimate->tax_exempt,
                        'exemptSales' => $estimate->exempt_minor,
                        'customer' => $estimate->to_name,
                    ])
                    @if ($estimate->tax_minor !== 0)
                        <p class="server-note">{{ InvoicePdfs::ESTIMATE_TAX_SENTENCE }}</p>
                    @endif
                </div>
                @if ($estimate->tax_exempt && (string) $estimate->tax_exempt_note !== '')
                    <p class="lock-line">{{ Icon::svg('info') }}<span><strong>Tax-exempt.</strong> {{ rtrim(trim((string) $estimate->tax_exempt_note), '.') }}. Printed on the estimate.</span></p>
                @endif
                @if ($estimate->notes !== null || $estimate->terms !== null)
                    <ul class="defs">
                        @if ($estimate->notes !== null)<li><strong>Notes</strong>: {{ $estimate->notes }}</li>@endif
                        @if ($estimate->terms !== null)<li><strong>Terms</strong>: {{ $estimate->terms }}</li>@endif
                    </ul>
                @endif
                <p class="final-line">{{ Icon::svg('lock') }}<span>Issued estimates are final: nothing changes them. A changed offer is a new estimate. An estimate is not in the books, and nothing is owed on it.</span></p>
            </div>
        </section>

        @if ($answers->count() > 1)
            <section class="panel" aria-labelledby="answers">
                <div class="panel-heading"><div><h2 id="answers">Every answer recorded</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The answers to {{ $number }}, in the order recorded</caption>
                    <thead><tr><th scope="col">Answer</th><th scope="col">Date</th><th scope="col">Note</th><th scope="col">Recorded</th></tr></thead>
                    <tbody>
                        @foreach ($answers as $answer)
                            @php($recordedOn = Clock::local($answer->recorded_at)->format('Y-m-d'))
                            <tr>
                                <td class="lead">{{ ucfirst($answer->answer) }}@if ($loop->last) <span class="chip">Counts</span>@endif</td>
                                <td data-label="Date"><time datetime="{{ $answerDate($answer) }}">{{ Figures::short($answerDate($answer)) }}</time></td>
                                <td class="full" data-label="Note">@if ($answer->note !== null){{ $answer->note }}@else<span class="muted-cell">None</span>@endif</td>
                                <td data-label="Recorded"><time datetime="{{ $recordedOn }}">{{ Figures::short($recordedOn) }}</time>@if (isset($people[$answer->recorded_by])) by {{ $people[$answer->recorded_by] }}@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="sign-rule">The answer recorded last counts, whatever its date.</p>
            </section>
        @endif

        @if (! $replaced)
            <section class="panel" aria-labelledby="left">
                <div class="panel-heading"><div><h2 id="left">Invoiced and left</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Each line of {{ $number }} and the invoice it is on</caption>
                    <thead><tr><th scope="col">Line</th><th scope="col">Invoiced on</th><th scope="col" class="num">Amount before tax</th></tr></thead>
                    <tbody>
                        @foreach ($reading->lines as $read)
                            <tr>
                                <td class="lead">{{ $read->line->description }}</td>
                                <td class="full" data-label="Invoiced on">@forelse ($read->on as $place){{ $loop->first ? '' : '; ' }}<span>@if ($place->invoice !== null)<a class="entry-no" href="{{ route('sales.invoice', $place->invoice) }}">{{ $place->invoice->number }}</a>@else @can('manage-sales')<a href="{{ route('sales.drafts.edit', $place->draftId) }}">An invoice draft</a>@else An invoice draft @endcan of <time datetime="{{ $place->madeOn }}">{{ Figures::words($place->madeOn) }}</time>@endif</span>@empty<span class="muted-cell">Not invoiced</span>@endforelse @foreach ($read->void as $place)
                                    @php($voidedOn = Dates::plain((string) $place->void->void_date))
                                    <span class="doc-ref"><a class="entry-no" href="{{ route('sales.invoice', $place->invoice) }}">{{ $place->invoice->number }}</a> is void since <time datetime="{{ $voidedOn }}">{{ Figures::words($voidedOn) }}</time>: it no longer counts.</span>
                                @endforeach</td>
                                <td class="num main-amount" data-label="Amount before tax">{{ Settling::plain($read->line->amount_minor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <dl class="figure-rows doc-totals">
                    <div><dt>Total before tax</dt><dd>{{ Figures::bracketed(Money::ofMinor($reading->beforeTax())) }}</dd></div>
                    <div><dt>Invoiced so far</dt><dd>{{ Figures::bracketed(Money::ofMinor($reading->invoicedSoFar())) }}</dd></div>
                    @if ($reading->ofItOnDrafts() !== 0)
                        <div class="note-fig"><dt>Of it on an invoice draft, not issued yet</dt><dd>{{ Figures::bracketed(Money::ofMinor($reading->ofItOnDrafts())) }}</dd></div>
                    @endif
                    <div class="total-fig"><dt>Left to invoice</dt><dd>{{ $reading->mayBeInvoiced() ? Figures::bracketed(Money::ofMinor($reading->rest())) : 'None' }}</dd></div>
                </dl>
                <p class="sign-rule">Counted before tax and at this estimate's own amounts, because each invoice works out its own sales tax. A line counts from the moment it is copied to an invoice draft. A discarded draft and a void invoice no longer count.@if (! $reading->mayBeInvoiced()) Nothing is left to invoice while it reads {{ $reading->words() }}.@endif</p>
            </section>
        @endif

        @includeWhen(! $replaced, 'estimates.actions')

        <section class="panel" aria-labelledby="pdf">
            <div class="panel-heading"><div><h2 id="pdf">The PDF and a message</h2></div></div>
            @if ($pdfFault !== null)
                <p class="disabled-note">Download and Print are off until the stored file is put back.</p>
            @else
                <div class="cluster"><a class="button secondary" href="{{ route('sales.estimates.pdf', ['estimate' => $estimate, 'download' => 1]) }}">{{ Icon::svg('download') }}<span>Download PDF</span></a><a class="button secondary" href="{{ route('sales.estimates.pdf', $estimate) }}">{{ BooksIcons::svg('print') }}<span>Print</span></a></div>
                <details class="copy-message"><summary>Copy message</summary>
                    <div class="message-copy">
                        <label for="msg">A subject and a message, ready to paste into your own email with the PDF</label>
                        <textarea id="msg" rows="9" readonly>{{ $message['text'] }}</textarea>
                    </div>
                </details>
                <p class="stored-line">{{ Icon::svg('lock') }}<span>Stored on <time datetime="{{ $issuedOn }}">{{ Figures::words($issuedOn) }}</time>, when it was issued, and checked against its fingerprint each time it is opened. It is never made again.</span></p>
            @endif
        </section>
    </div>
@endsection
