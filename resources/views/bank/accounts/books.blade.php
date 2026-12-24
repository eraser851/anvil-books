{{--
    What a match has in the books, each with a link to its page: "Expense 28 and Payment 17".
      items  App\Http\Banking\BankPages::inTheBooks()
--}}
@foreach ($items as $item)@if ($item['url'] !== null)<a class="entry-no" href="{{ $item['url'] }}">{{ $item['name'] }}</a>@else{{ $item['name'] }}@endif @if ($loop->remaining > 1){{ ', ' }}@elseif ($loop->remaining === 1){{ ' and ' }}@endif @endforeach
