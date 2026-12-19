{{--
    Close through a month end (mockups/books-0.6, close and close-empty).
      id         the select's id
      monthEnds  the month ends that can be closed through, oldest first
      yearToClose  a fiscal year that ended and is not closed, or null
--}}
@use('App\Http\Books\Figures')
<section class="panel" aria-labelledby="{{ $id }}-h">
    <div class="panel-heading"><div><p class="eyebrow">Month end</p><h2 id="{{ $id }}-h">Close through a month end</h2></div></div>
    @if ($monthEnds === [])
        <p class="disabled-note">No month end can be closed now: {{ $yearToClose !== null ? 'the next one ends fiscal year '.$yearToClose.', which is closed with its checklist.' : 'the next month end has not passed yet.' }}</p>
    @else
        <form method="post" action="{{ route('close.store') }}" class="stack" aria-label="Close through a month end">
            @csrf
            <div class="field"><label for="{{ $id }}">Close through</label><select id="{{ $id }}" name="through">
                @foreach ($monthEnds as $date)
                    <option value="{{ $date }}" @selected($loop->last)>{{ Figures::words($date) }}</option>
                @endforeach
            </select><p class="help">The last day of a month after the lock date.</p></div>
            <div class="cluster"><button type="submit" class="button primary">Close</button></div>
        </form>
    @endif
    @if ($yearToClose !== null)
        <p class="card-foot">Fiscal year {{ $yearToClose }} has ended. <a href="{{ route('close.year', $yearToClose) }}">Close the year {{ $yearToClose }}</a>, after its checklist.</p>
    @endif
</section>
