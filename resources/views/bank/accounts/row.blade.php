{{--
    One row of the lines to match (mockups/books-0.9, match): the bank's side, then two slots that stand empty
    until the screens' part B: what it may be in the books, and what can be done about it.
      account  App\Models\LedgerAccount
      bank     list of App\Models\BankLine: one, or several that go together
      books    markup of the books' side (bank.partials.side with books => true), or null (optional)
      act      markup of the row's buttons, or null (optional)
    A list whose rows have neither carries the class one-col; one with both, none.
--}}
@use('App\Http\Banking\BankPages')
@use('App\Ledger\Dates')
<li id="line-{{ $bank[0]->id }}">
    @include('bank.partials.side', ['label' => count($bank) === 1 ? 'The bank\'s line' : 'The bank\'s lines', 'lines' => array_map(static fn ($line): array => [BankPages::words($line), Dates::plain($line->line_date), $line->amount_minor, null, $line->check_number], $bank), 'books' => false, 'why' => null])
    {{ $books ?? '' }}
    @if (($act ?? null) !== null)<div class="m-act">{{ $act }}</div>@endif
</li>
