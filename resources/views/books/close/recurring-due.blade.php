{{--
    Under the year close's checks: how many recurring dates of the year, or before it, are still due
    (mockups/books-0.12, year-close). It is said and stops nothing, and nothing of it is kept.
      recurringDue   lines (App\Recurring\DueLine, the earliest first), earlier
      year, end, nextStart, alreadyClosed
--}}
@use('App\Http\Books\Figures')
@php
    $due = $recurringDue['lines'];
    $shown = array_slice($due, 0, 3);
    $more = count($due) - count($shown);
    $one = count($due) === 1;
    $when = $recurringDue['earlier'] ? "in {$year} or before it" : "in {$year}";
@endphp
@if ($due === [])
    <p class="sign-rule">No recurring date up to <time datetime="{{ $end }}">{{ Figures::words($end) }}</time> is still due.</p>
@else
    <p class="sign-rule">{{ Figures::count(count($due), 'recurring date', 'recurring dates') }} {{ $when }} {{ $one ? 'is' : 'are' }} still due: @foreach ($shown as $line)<a class="entry-no" href="{{ route('recurring.schedules.show', $line->schedule) }}">{{ $line->schedule->name }}</a>, <time datetime="{{ $line->dueDate }}">{{ Figures::words($line->dueDate) }}</time>{{ $loop->last ? ($more === 0 ? '.' : "; and {$more} more.") : ';' }} @endforeach
    @if ($alreadyClosed)
        {{ $one ? 'It is' : 'Each is' }} offered dated <time datetime="{{ $due[0]->offeredDate }}">{{ Figures::words($due[0]->offeredDate) }}</time>, the first open date: <a href="{{ route('recurring') }}">see what is due</a>.
    @elseif ($one)
        That stops nothing. If it belongs in {{ $year }}, <a href="{{ route('recurring') }}">make it</a> before you close; after that it is offered dated <time datetime="{{ $nextStart }}">{{ Figures::words($nextStart) }}</time>.
    @else
        That stops nothing. <a href="{{ route('recurring') }}">Make those</a> that belong in {{ $year }} before you close; after that each is offered dated <time datetime="{{ $nextStart }}">{{ Figures::words($nextStart) }}</time>.
    @endif
    </p>
@endif
