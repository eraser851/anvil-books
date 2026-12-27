{{--
    Why a document is not voided, in one paragraph; a sentence about the bank begins with a link to what is in the way.
      refusals  list of App\Ledger\Refusal
      entryId   the document's entry
      documents  whether they name bills, payments or credits, each to be a link (optional)
--}}
@php($leads = app(App\Http\Banking\AtTheBank::class)->leads($refusals, $entryId))
@foreach ($refusals as $index => $refusal)@if (isset($leads[$index]))<a href="{{ $leads[$index]['href'] }}">{{ $leads[$index]['text'] }}</a>{{ mb_substr($refusal->sentence, mb_strlen($leads[$index]['text'])) }}@elseif ($documents ?? false){{ App\Http\Bills\BillLinks::in($refusal->sentence) }}@else{{ $refusal->sentence }}@endif{{ $loop->last ? '' : ' ' }}@endforeach
