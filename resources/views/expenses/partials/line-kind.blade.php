{{--
    What kind of account a line is on, under it, when it is not an expense (mockups/books-0.8,
    BM132 to BM146): an icon and a sentence, never a colour alone.
      words  App\Http\Expenses\ExpenseWords::lineKind()
      id     its id, where a field names it in aria-describedby (optional)
--}}
<p class="line-kind" @if (($id ?? null) !== null) id="{{ $id }}" @endif>{{ \Anvil\Ui\Icon::svg('info') }}<span>{{ $words }}</span></p>
