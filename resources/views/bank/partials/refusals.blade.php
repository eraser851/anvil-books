{{--
    Why a document is not voided, in one paragraph; a sentence about the bank begins with a link to what is in the way.
      refusals  list of App\Ledger\Refusal
      entryId   the document's entry
--}}
@php($leads = app(App\Http\Banking\AtTheBank::class)->leads($refusals, $entryId))
@foreach ($refusals as $index => $refusal)@if (isset($leads[$index]))<a href="{{ $leads[$index]['href'] }}">{{ $leads[$index]['text'] }}</a>{{ mb_substr($refusal->sentence, mb_strlen($leads[$index]['text'])) }}@else{{ $refusal->sentence }}@endif{{ $loop->last ? '' : ' ' }}@endforeach
