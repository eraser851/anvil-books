{{--
    Before bills have a start date, their pages say so first, in one sentence, with the way to
    set it (Settings › Bills) for whoever may (mockups/books-0.11, BM274).
      startDate  the start date for bills, or null: then the sentence is drawn
--}}
@if ($startDate === null)
    <div class="notice info" role="status"><strong>Bills have no start date yet.</strong> Nothing can be recorded or carried in until it is set: @can('record-expenses')<a href="{{ route('bills-settings.edit') }}">set it in Settings, Bills</a>.@else the owner sets it in Settings, Bills.@endcan</div>
@endif
