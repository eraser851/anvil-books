{{--
    Over the bill's or the expense's form a schedule's date opens (mockups/books-0.12, make-bill,
    make-expense).
      made  schedule, date, action
--}}
@use('App\Http\Books\Figures')
<div class="notice info" role="status"><strong>Filled from the schedule <a href="{{ route('recurring.schedules.show', $made['schedule']) }}">{{ $made['schedule']->name }}</a>, for <time datetime="{{ $made['date'] }}">{{ Figures::words($made['date']) }}</time>.</strong> Change anything that was different this time: the schedule stays as it is.</div>
