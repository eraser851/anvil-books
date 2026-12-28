{{--
    The tabs of Recurring (mockups/books-0.12): what is due, with how many dates, and the schedules.
      current  the route name of the tab this page belongs to
      due      how many dates are due
--}}
<nav class="subnav" aria-label="Recurring"><ul class="tabs">
    <li><a href="{{ route('recurring') }}" @if ($current === 'recurring') aria-current="page" @endif>Due{{ $due > 0 ? " ({$due})" : '' }}</a></li>
    <li><a href="{{ route('recurring.schedules') }}" @if ($current === 'recurring.schedules') aria-current="page" @endif>Schedules</a></li>
</ul></nav>
