{{--
    Matches with one side after the end date (mockups/books-0.9, reconcile-straddle).
      matches  list of App\Banking\StraddlingMatch
      books    App\Http\Banking\StatementWords::inTheBooks()['straddling']
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
<table class="amount-table rtable">
    <caption class="visually-hidden">Matches with one side after the end date</caption>
    <thead><tr><th scope="col">The bank's line</th><th scope="col">Bank's date</th><th scope="col">In the books</th><th scope="col">Books' date</th><th scope="col" class="num">Amount</th></tr></thead>
    <tbody>
        @foreach ($matches as $match)
            <tr>
                <td class="lead">@foreach ($match->bankLines as $line)<span class="m-one">{{ BankPages::words($line) }}</span>@endforeach</td>
                <td class="full" data-label="Bank's date">@foreach ($match->bankLines as $line)@php($date = Dates::plain($line->line_date))<span class="m-one"><time datetime="{{ $date }}">{{ Figures::short($date) }}</time></span>@endforeach</td>
                <td class="full" data-label="In the books">@foreach ($books[$loop->index] as $item)<span class="m-one">@if ($item['url'] !== null)<a class="entry-no" href="{{ $item['url'] }}">{{ $item['name'] }}</a>@else{{ $item['name'] }}@endif</span>@endforeach</td>
                <td class="full" data-label="Books' date">@foreach ($books[$loop->index] as $item)<span class="m-one"><time datetime="{{ $item['date'] }}">{{ Figures::short($item['date']) }}</time></span>@endforeach</td>
                <td class="num main-amount" data-label="Amount">{{ Settling::plain($match->amountMinor) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
<p class="sign-rule">The bank and the books have these on different days, one by the end date and one after it. The statement still agrees.</p>
