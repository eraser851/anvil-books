{{--
    On the void of a document that answers a schedule's date: what becomes of the date
    (mockups/books-0.12, bill-void-form). A bill's and an expense's copy answers it only once it is
    recorded; an invoice's copy is a draft, which answers it at once.
      document  App\Models\VendorBill, App\Models\Expense or App\Models\Invoice
--}}
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')
@php
    $answers = app(App\Recurring\Answers::class)->naming($document);
@endphp
@if ($answers !== null)
    @php
        $dueDate = Dates::plain((string) $answers->due_date);
        $dueWords = Figures::words($dueDate);
        $isInvoice = $document instanceof App\Models\Invoice;
        $what = $isInvoice ? $document->number : $document->label();
        $retired = $answers->schedule->isRetired();
    @endphp
    <div class="notice info" role="status"><strong>{{ $what }} answers a date of the schedule <a href="{{ route('recurring.schedules.show', $answers->schedule_id) }}">{{ $answers->schedule->name }}</a>.</strong>
        @if ($retired)
            The schedule is retired, so <time datetime="{{ $dueDate }}">{{ $dueWords }}</time> does not come due again.
        @else
            With "Void{{ $isInvoice ? '' : " {$what}" }}", <time datetime="{{ $dueDate }}">{{ $dueWords }}</time> is due again: make it once more, or skip it.
            @if ($isInvoice)
                With "Void and copy to a new draft", the draft answers that date.
            @else
                With "Void and copy", the copy answers that date once it is recorded; the date is due again until then.
            @endif
        @endif
    </div>
@endif
