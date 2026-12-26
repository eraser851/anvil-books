{{--
    "Matched" or "Reconciled": nothing while the bank has not shown it.
      atTheBank  App\Http\Banking\AtTheBank::of()
--}}
@if (array_filter(array_column($atTheBank, 'through')) !== [])
    <span class="chip ok">Reconciled</span>
@elseif (in_array(true, array_column($atTheBank, 'matched'), true))
    <span class="chip accent">Matched</span>
@endif
