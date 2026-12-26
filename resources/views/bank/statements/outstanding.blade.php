{{--
    What is in the books and not on a statement of the bank's yet.
      items    App\Http\Banking\StatementWords::inTheBooks()['outstanding']
      total    what they come to
      left     how many entries are left out with their reversals
      caption  what the table is
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@if ($items === [])
    <p>Nothing: the bank has shown everything in the books by then.</p>
@else
    <table class="amount-table rtable money-lines">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead><tr><th scope="col">In the books</th><th scope="col">Date</th><th scope="col" class="num">Amount</th></tr></thead>
        <tbody>
            @foreach ($items as $item)
                <tr>
                    <td class="lead">@if ($item['url'] !== null)<a class="entry-no" href="{{ $item['url'] }}">{{ $item['name'] }}</a>@else{{ $item['name'] }}@endif <span class="m-sub">{{ $item['words'] }}</span></td>
                    <td data-label="Date"><time datetime="{{ $item['date'] }}">{{ Figures::short($item['date']) }}</time></td>
                    <td class="num main-amount" data-label="Amount">{{ Settling::plain($item['amount']) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot><tr class="total-row"><td class="full" colspan="2">Outstanding</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($total) }}</td></tr></tfoot>
    </table>
@endif
@if ($left > 0)
    <p class="sign-rule">{{ $left === 1 ? 'One entry and its reversal are' : "{$left} entries and their reversals are" }} left out: the bank shows neither, and together they come to nothing.</p>
@endif
