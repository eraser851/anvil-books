{{--
    Before invoicing has a start date, every Sales page says so first, in one sentence, with
    the way to set it (Settings › Invoicing) for whoever may.
      startDate  the invoicing start date, or null: then the sentence is drawn
--}}
@if ($startDate === null)
    <div class="notice info" role="status"><strong>Invoicing has no start date yet.</strong> Nothing can be issued or carried in until it is set: @can('manage-sales')<a href="{{ route('invoicing-settings.edit') }}">set it in Settings, Invoicing</a>.@else the owner sets it in Settings, Invoicing.@endcan</div>
@endif
