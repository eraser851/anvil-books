{{--
    "What can happen next" on an invoice's page (mockups/books-0.7: invoice-issued,
    invoice-part-paid, invoice-paid, invoice-written-off). Each action is a button when it is
    allowed; when it is not, its name says "not available" in words and the reason the service
    gives follows, with no button. A void invoice has none; while a write-off stands, the one
    thing to do is undo it. Asks manage-sales: a reader sees the page without it.
    Reads the invoice page's own variables: invoice, actions, writeOff, entries, void, number, key.
--}}
@php
    $why = static fn (array $refusals): string => implode(' ', array_map(static fn ($refusal): string => $refusal->sentence, $refusals));
    $groups = [];

    if ($void === null && $writeOff === null && $actions !== null) {
        $groups[] = [
            'buttons' => array_values(array_filter([
                $actions['pay'] === [] ? ['Record a payment', route('sales.payments.create', ['invoice' => $invoice->id]), 'primary'] : null,
                $actions['apply'] === [] ? ['Apply credit', route('sales.credit.apply', ['customer' => $invoice->contact_id, 'invoice' => $invoice->id]), 'secondary'] : null,
            ])),
            'off' => array_values(array_filter([
                $actions['pay'] !== [] ? 'Record a payment is not available: '.$why($actions['pay']) : null,
                $actions['apply'] !== [] ? 'Apply credit is not available: '.$why($actions['apply']) : null,
            ])),
            'text' => 'A payment can pay this and other invoices at once. Credit is money the customer paid in before and has not used.',
        ];
        $groups[] = [
            'buttons' => $actions['credit_note'] === [] ? [['Credit note', route('sales.credit-notes.create', $invoice), 'secondary']] : [],
            'off' => $actions['credit_note'] !== [] ? ['Credit note is not available: '.$why($actions['credit_note'])] : [],
            'text' => 'For a change after the fact: a return, a price lowered, part of the work not done. It lowers what is owed on '.$number.'.',
        ];
        if ($invoice->kind === 'invoice') {
            $groups[] = [
                'buttons' => [['Repeat this', route('recurring.schedules.create', ['kind' => 'invoice', 'from' => $invoice->id]), 'secondary']],
                'off' => [],
                'text' => "For work you bill again. It opens a new schedule filled from {$number}: you say how often and from when. {$number} does not change.",
            ];
        }

        $groups[] = [
            'buttons' => $actions['void'] === [] ? array_values(array_filter([['Void', route('sales.invoice.void', $invoice), 'secondary'], $invoice->kind === 'invoice' ? ['Void and copy to a new draft', route('sales.invoice.void', ['invoice' => $invoice->id, 'copy' => 1]), 'secondary'] : null])) : [],
            'off' => $actions['void'] !== [] ? ['Void is not available: '.$why($actions['void'])] : [],
            'text' => 'For a mistake. A void cancels the invoice by a reversal entry; it keeps its number and its PDF.',
        ];
        $groups[] = [
            'buttons' => $actions['write_off'] === [] ? [['Write off', route('sales.write-offs.create', $invoice), 'secondary']] : [],
            'off' => $actions['write_off'] !== [] ? ['Write off is not available: '.$why($actions['write_off'])] : [],
            'text' => 'Give up on the whole open balance, moved to an expense (bad debts).',
        ];
    }
@endphp
@can('manage-sales')
    @if ($void === null && ($writeOff !== null || $groups !== []))
        <section class="panel" aria-labelledby="act-{{ $key }}">
            <div class="panel-heading"><div><h2 id="act-{{ $key }}">Paying, crediting, correcting</h2></div></div>
            <div class="doc-actions">
                @if ($writeOff !== null)
                    @php($writeOffEntry = $entries->get($writeOff->entry_id))
                    <div><div class="cluster"><a class="button secondary" href="{{ route('sales.write-off.undo', $writeOff) }}">Undo the write-off</a></div><p>A write-off stands: {{ $number }} takes no payment, credit or void until it is undone. Undoing it is a reversal of {{ 'its entry' }}@if ($writeOffEntry !== null), <a class="entry-no" href="{{ route('journal.entry', $writeOffEntry->id) }}">{{ $writeOffEntry->number }}</a>@endif, dated in open books.</p></div>
                @else
                    @foreach ($groups as $group)
                        <div>
                            <div class="cluster">
                                @foreach ($group['buttons'] as [$label, $href, $kind])
                                    <a class="button {{ $kind }}" href="{{ $href }}">{{ $label }}</a>
                                @endforeach
                                @if ($group['buttons'] === [])
                                    <span class="action-off">Not available now</span>
                                @endif
                            </div>
                            <div class="action-words">
                                <p>{{ $group['text'] }}</p>
                                @foreach ($group['off'] as $sentence)
                                    <p class="disabled-note">{{ $sentence }}</p>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                @endif
            </div>
        </section>
    @endif
@endcan
