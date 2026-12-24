{{--
    What the bank has of a document, among its facts (mockups/books-0.9, expense-bank-line and void-refused-matched).
      atTheBank  App\Http\Banking\AtTheBank::of(): a fact for each of its bank and card accounts
--}}
@foreach ($atTheBank as $fact)
    <div><dt>{{ $fact['term'] }}</dt><dd>@if ($fact['account'] !== null){{ $fact['account'] }}, @endif @include('bank.partials.at-the-bank-words')</dd></div>
@endforeach
