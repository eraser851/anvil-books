{{--
    Over a draft made from a schedule: which one, for which date, and what answers that date
    (mockups/books-0.12, invoice-draft-made). Nothing when the draft was made by itself.
      draft  App\Models\InvoiceDraft or App\Models\JournalDraft
--}}
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')
@php
    $answers = app(App\Recurring\Answers::class)->naming($draft);
@endphp
@if ($answers !== null)
    @php
        $dueDate = Dates::plain((string) $answers->due_date);
        $ofAnInvoice = $draft instanceof App\Models\InvoiceDraft;
        $retired = $answers->schedule->isRetired();
    @endphp
    <div class="notice info" role="status"><strong>Filled from the schedule <a href="{{ route('recurring.schedules.show', $answers->schedule_id) }}">{{ $answers->schedule->name }}</a>, for <time datetime="{{ $dueDate }}">{{ Figures::words($dueDate) }}</time>.</strong>
        @if ($ofAnInvoice)
            That date is answered while this draft, or the invoice issued from it, stands.@if (! $retired) Discard the draft, or void the invoice, and the date is due again.@endif
        @else
            That date is answered while this draft, or the entry posted from it, is there.@if (! $retired) Discard the draft, and the date is due again. Once it is posted the date stays answered, also when the entry is reversed.@endif
        @endif
        @if ($retired) The schedule is retired, so the date does not come due again.@endif
    </div>
@endif
