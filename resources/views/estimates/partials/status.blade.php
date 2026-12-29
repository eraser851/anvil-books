{{--
    What an estimate reads, in a row of a list: its one status, and what replaced it.
      status      App\Estimates\EstimateState's value, or "draft"
      replacedBy  App\Models\Estimate, or null
--}}
@use('App\Http\Controllers\Sales\EstimatesController')
<span class="{{ ['draft' => 'chip', 'open' => 'chip accent', 'accepted' => 'chip ok', 'out of date' => 'chip warn'][$status] ?? 'chip off' }}">{{ EstimatesController::statuses()[$status] }}</span>@if ($replacedBy !== null) <span class="doc-ref">by <a class="entry-no" href="{{ route('sales.estimates.show', $replacedBy) }}">{{ $replacedBy->number }}</a></span>@endif
