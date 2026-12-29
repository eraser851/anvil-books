{{--
    "What can happen next" on an estimate's page (mockups/books-0.13: estimate-issued,
    estimate-part-invoiced), drawn unless it was replaced: record an answer, and replace it. When it
    can't be replaced, the reason stands where the button would. Asks manage-sales: a reader sees the
    page without it. Replace is a form, because it starts a draft.
    Reads the page's own variables: estimate, reading, number, replaceKey.
--}}
@php
    $documents = collect($reading->invoicedLines())->flatMap(static fn ($read): array => $read->on)
        ->map(static fn ($place): string => $place->invoice?->number ?? 'an invoice draft')->unique()->join(', ', ' and ');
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
