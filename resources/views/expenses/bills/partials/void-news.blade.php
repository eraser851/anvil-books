{{--
    On the page of a payment, a credit or a refund: its void, and the one it was copied from
    (mockups/books-0.11, BM293 and BM294).
      document     the document; name: its label
      date         its own date
      noun         "payment", "credit", "refund"
      void, voidedBy, copied_from, copies  as its reading and App\Http\Bills\BillPages give them
--}}
@use('App\Bills\BillSettlements')
@use('App\Http\Bills\BillLinks')
@use('App\Http\Books\Figures')
@if ($void !== null)
    @php($reason = preg_match('/[.!?]$/', rtrim($void['reason'])) === 1 ? rtrim($void['reason']) : rtrim($void['reason']).'.')
    <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $void['date'] }}">{{ Figures::words($void['date']) }}</time>@if ($voidedBy !== null) by {{ $voidedBy }},@endif with <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a>:</strong> {{ $reason }} {{ $name }} keeps its number; it counts nothing.@foreach ($copies ?? [] as $copy) It was copied to <a class="entry-no" href="{{ BillLinks::to($copy) }}">{{ $copy->label() }}</a>.@endforeach</div>
@endif
@if (($copied_from ?? null) !== null)
    @php($copiedDate = BillSettlements::dateOf($copied_from))
    <div class="notice info" role="status"><strong>A copy.</strong> Made by "Void and copy" from <a class="entry-no" href="{{ BillLinks::to($copied_from) }}">{{ $copied_from->label() }}</a>, which is void.@if ($copiedDate === $date) It kept that {{ $noun }}'s date, <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>.@else That {{ $noun }} was dated <time datetime="{{ $copiedDate }}">{{ Figures::words($copiedDate) }}</time>.@endif</div>
@endif
