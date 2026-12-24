{{--
    "August 5, 2027, reconciled through August 31, 2027", the first words a link to the match.
      fact  one of App\Http\Banking\AtTheBank::of()
--}}
@if ($fact['url'] !== null)<a href="{{ $fact['url'] }}">{{ $fact['words'] }}</a>@else{{ $fact['words'] }}@endif{{ $fact['through'] === null ? '' : ', reconciled through '.App\Http\Books\Figures::words($fact['through']) }}
