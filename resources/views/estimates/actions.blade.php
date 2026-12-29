{{--
    "What can happen next" on an estimate's page (mockups/books-0.13: estimate-issued,
    estimate-part-invoiced, estimate-all-invoiced), drawn unless it was replaced: record an answer,
    make an invoice of it, and replace it. Where one can't be done, the reason stands where its button
    would. Asks manage-sales: a reader sees the page without it. Replace is a form, because it starts
    a draft.
    Reads the page's own variables: estimate, reading, number, replaceKey.
--}}
@php
    $documents = collect($reading->invoicedLines())->flatMap(static fn ($read): array => $read->on)
        ->map(static fn ($place): string => $place->invoice?->number ?? 'an invoice draft')->unique()->join(', ', ' and ');
    $allInvoiced = count($reading->invoicedLines()) === count($reading->lines);
@endphp
@can('manage-sales')
    <section class="panel" aria-labelledby="next">
        <div class="panel-heading"><div><h2 id="next">What can happen next</h2></div></div>
        <div class="doc-actions">
            @if ($reading->mayBeAnswered())
                <div>
                    <div class="cluster"><a class="button {{ $reading->answer === null ? 'primary' : 'secondary' }}" href="{{ route('sales.estimates.answer', $estimate) }}">Record an answer</a></div>
                    <div class="action-words"><p>@if ($reading->answer === null)Accepted, declined or withdrawn, with its date and a note. You record it: nothing is sent to {{ $estimate->to_name }}.@else If the customer changes their mind. The answer recorded last counts, and the earlier one is kept.@endif</p></div>
                </div>
            @endif
            <div>
                @if ($reading->mayBeInvoiced())
                    <div class="cluster"><a class="button {{ $reading->answer !== null && ! $allInvoiced ? 'primary' : 'secondary' }}" href="{{ route('sales.estimates.copy', $estimate) }}">Make an invoice</a></div>
                    <div class="action-words"><p>{{ $allInvoiced ? 'Every line is invoiced. A line can be taken again, with a tick.' : 'Choose all the lines or some of them. They are copied to an invoice draft, which can be changed before it is issued.' }}</p></div>
                @else
                    <div class="cluster"><span class="action-off">Not available now</span></div>
                    <div class="action-words">
                        <p>Choose all the lines or some of them. They are copied to an invoice draft, which can be changed before it is issued.</p>
                        <p class="disabled-note">Make an invoice is not available: {{ $number }} was {{ $reading->state->value }}. Record a new answer first.</p>
                    </div>
                @endif
            </div>
            <div>
                <div class="cluster">
                    @if ($reading->mayBeReplaced())
                        <form method="post" action="{{ route('sales.estimates.replace', $estimate) }}">
                            @csrf
                            <input type="hidden" name="form_key" value="{{ $replaceKey }}">
                            <button type="submit" class="button secondary">Replace</button>
                        </form>
                    @else
                        <span class="action-off">Not available now</span>
                    @endif
                </div>
                <div class="action-words">
                    <p>For a changed offer: a new estimate, filled from this one, with a number of its own. {{ $number }} then reads replaced.</p>
                    @if (! $reading->mayBeReplaced())
                        <p class="disabled-note">Replace is not available: a line of {{ $number }} is on {{ $documents }}. For more work, write a new estimate.</p>
                    @endif
                </div>
            </div>
        </div>
    </section>
@endcan
