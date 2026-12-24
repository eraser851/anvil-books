{{--
    Both sides of one match that was made.
      account, bank, books  as MatchesController gives them
      why                   a sentence under the books' side, or null
--}}
@use('App\Http\Banking\BankPages')
<ul class="match-list two-col"><li>
    @if ($bank === [])
        <div class="m-side"><p class="m-label">The bank's line</p><p>None. These cancel each other in the books, so the bank never shows them.</p></div>
    @else
        @include('bank.partials.side', ['label' => count($bank) === 1 ? 'The bank\'s line' : 'The bank\'s lines', 'lines' => BankPages::side($bank), 'sum' => true])
    @endif
    @if ($books === [])
        <div class="m-side m-books"><p class="m-label">In the books</p><p>Nothing. These lines of the bank cancel each other.</p></div>
    @else
        @include('bank.partials.books-side', ['label' => 'In the books', 'items' => $books])
    @endif
</li></ul>
