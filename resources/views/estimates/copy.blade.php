@extends('anvil-ui::layouts.app')

{{--
    Choosing the lines of an estimate to copy to an invoice draft (EstimateCopiesController;
    mockups/books-0.13, choose-lines and choose-lines-refused).
      estimate  App\Models\Estimate
      preview   App\Estimates\CopyPreview: each line and where it is, the lines chosen, the day the
                draft would be dated
      contact   App\Models\Contact, or null
      again     whether the tick that takes a line again was given
      key       the form's request key
      problems  App\Http\Books\Problems
--}}

@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Invoicing\InvoiceArithmetic')
@use('App\Ledger\Dates')

@php
    $number = $estimate->number;
    $reading = $preview->reading;
    $needsTick = $problems->field('ch-again') !== null;
@endphp

@section('title', 'Make an invoice from '.$number)
@section('eyebrow', 'Estimate '.$number)
@section('heading', 'Make an invoice')

@section('content')
    <p class="page-lead">Choose the lines to copy to an invoice draft. The draft can be changed before it is issued.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'No draft was made.'])

        <section class="panel" aria-labelledby="ch-what">
            <h2 id="ch-what" class="visually-hidden">The estimate and its lines</h2>
            <dl class="entry-facts">
                <div><dt>For</dt><dd>@include('estimates.partials.for')</dd></div>
                <div><dt>Total before tax</dt><dd>{{ Figures::money(Money::ofMinor($reading->beforeTax())) }}</dd></div>
                <div><dt>Invoiced so far</dt><dd>{{ Figures::money(Money::ofMinor($reading->invoicedSoFar())) }}</dd></div>
                <div><dt>Left to invoice</dt><dd>{{ $reading->mayBeInvoiced() ? Figures::money(Money::ofMinor($reading->rest())) : 'None' }}</dd></div>
            </dl>
            <form method="post" action="{{ route('sales.estimates.copy.store', $estimate) }}" class="stack-lg" novalidate aria-label="Which lines">
                @csrf
                <input type="hidden" name="key" value="{{ $key }}">
                <div>
                    <table class="amount-table rtable apply-table">
                        <caption class="visually-hidden">The lines of {{ $number }}, each with a tick to copy it</caption>
                        <thead><tr><th scope="col">Copy</th><th scope="col" class="num">Amount before tax</th></tr></thead>
                        <tbody>
                            @foreach ($reading->lines as $read)
                                @php
                                    $line = $read->line;
                                    $bad = $problems->lineIsBad($line->line_no);
                                @endphp
                                <tr @class(['bad' => $bad])>
                                    <td class="lead"><label class="choice"><input type="checkbox" id="ch-{{ $line->line_no }}" name="lines[]" value="{{ $line->line_no }}" @checked(in_array($line->line_no, $preview->chosen, true)) {!! $problems->attributes($bad ? 'ch-again' : 'ch-lines') !!}><span>{{ $line->description }} <span class="help">{{ InvoiceArithmetic::quantityText((string) $line->quantity) }} at {{ Settling::plain($line->unit_price_minor) }}, {{ $line->taxable ? 'taxable' : 'not taxable' }}</span></span></label>
                                        @if ($read->isInvoiced())
                                            <p class="line-kind">{{ Icon::svg('info') }}<span>This line is on @foreach ($read->on as $place)@php($day = $place->invoice === null ? $place->madeOn : Dates::plain((string) $place->invoice->issue_date)){{ $loop->first ? '' : ' and ' }}@if ($place->invoice !== null)<a class="entry-no" href="{{ route('sales.invoice', $place->invoice) }}">{{ $place->invoice->number }}</a>@else<a href="{{ route('sales.drafts.edit', $place->draftId) }}">an invoice draft</a>@endif of <time datetime="{{ $day }}">{{ Figures::words($day) }}</time>@endforeach already.</span></p>
                                        @endif
                                    </td>
                                    <td class="num main-amount" data-label="Amount before tax">{{ Settling::plain($line->amount_minor) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @include('books.partials.field-error', ['id' => 'ch-lines'])
                </div>
                @if ($preview->offersTheTick() || $needsTick)
                    <div @class(['keep-credit', 'bad' => $needsTick])><label class="choice"><input type="checkbox" id="ch-again" name="again" value="1" @checked($again) {!! $problems->attributesWithHelp('ch-again') !!}> Take a line again that is invoiced already</label><p class="help" id="ch-again-help">Needed only if you choose a line marked as being on an invoice: for the same parts a second time, for example.</p>@include('books.partials.field-error', ['id' => 'ch-again'])</div>
                @endif
                <ul class="defs">
                    <li>The draft is dated today, <time datetime="{{ $preview->date }}">{{ Figures::words($preview->date) }}</time>{{ $estimate->tax_minor === 0 ? '.' : ', and works out its sales tax at the rate on its own date.' }}</li>
                    <li>The introduction, notes and terms of {{ $number }} are not copied.</li>
                </ul>
                <div class="cluster form-actions"><button type="submit" class="button primary">Make the invoice draft</button><a class="button secondary" href="{{ route('sales.estimates.show', $estimate) }}">Back to {{ $number }}</a></div>
            </form>
        </section>
    </div>
@endsection
