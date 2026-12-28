{{--
    "Made from", among a document's facts: the schedule and the date it was made for or linked to
    (mockups/books-0.12, bill-void-form; answer 9). Nothing when it answers none.
      document  a bill, an expense, an invoice or a journal entry (App\Recurring\Answers::naming())
--}}
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')
@use('App\Models\ScheduleOccurrence')
@php($answers = app(App\Recurring\Answers::class)->naming($document))
@if ($answers !== null)
    @php($dueDate = Dates::plain((string) $answers->due_date))
    <div><dt>{{ $answers->answer === ScheduleOccurrence::LINKED ? 'Linked to' : 'Made from' }}</dt><dd><a href="{{ route('recurring.schedules.show', $answers->schedule_id) }}">{{ $answers->schedule->name }}</a>, for <time datetime="{{ $dueDate }}">{{ Figures::words($dueDate) }}</time></dd></div>
@endif
