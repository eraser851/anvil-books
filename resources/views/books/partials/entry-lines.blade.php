{{--
    The lines of an entry as a table of fields (mockups/books-0.6, entry-draft); on a
    phone each line is a card. Without JavaScript, "Remove line n" and "Add a line" send
    the form back and it is drawn again (nothing is saved); the page script
    (resources/js/journal-lines.js) does the same in the page and keeps the totals.
      form      App\Http\Books\EntryForm
      problems  App\Http\Books\Problems
      accounts  list of [id, label] for the account lists
      contacts  list of [id, label] for the contact lists
      case      a word for the table's data-case (optional)
--}}
@use('Anvil\Ui\Icon')
<table class="entry-lines" data-entry-lines>
    <caption class="visually-hidden">The entry's lines</caption>
    <thead><tr><th scope="col"><span class="visually-hidden">Line</span></th><th scope="col">Account</th><th scope="col">Debit</th><th scope="col">Credit</th><th scope="col">Contact</th><th scope="col">Line memo</th><th scope="col"><span class="visually-hidden">Remove</span></th></tr></thead>
    <tbody>
        @foreach ($form->shownRows() as $row)
            @php($n = $loop->iteration)
            <tr @if ($problems->lineIsBad($n)) class="bad" @endif data-line>
                <td class="line-no"><span aria-hidden="true" data-line-no>{{ $n }}</span><span class="visually-hidden" data-line-name>Line {{ $n }}</span></td>
                <td class="c-account"><label class="cell-label" for="l{{ $n }}-account">Account<span class="visually-hidden">, line {{ $n }}</span></label><select id="l{{ $n }}-account" name="lines[{{ $n }}][account]" data-field="account" {!! $problems->attributes("l{$n}-account") !!}>
                    <option value="">Choose an account</option>
                    @foreach ($accounts as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $row['account'])>{{ $label }}</option>
                    @endforeach
                </select>@include('books.partials.field-error', ['id' => "l{$n}-account", 'class' => 'cell-error'])</td>
                <td class="c-amount"><label class="cell-label" for="l{{ $n }}-debit">Debit<span class="visually-hidden">, line {{ $n }}</span></label><input class="amount-in" id="l{{ $n }}-debit" name="lines[{{ $n }}][debit]" inputmode="decimal" autocomplete="off" value="{{ $row['debit'] }}" data-field="debit" {!! $problems->attributes("l{$n}-debit") !!}>@include('books.partials.field-error', ['id' => "l{$n}-debit", 'class' => 'cell-error'])</td>
                <td class="c-amount"><label class="cell-label" for="l{{ $n }}-credit">Credit<span class="visually-hidden">, line {{ $n }}</span></label><input class="amount-in" id="l{{ $n }}-credit" name="lines[{{ $n }}][credit]" inputmode="decimal" autocomplete="off" value="{{ $row['credit'] }}" data-field="credit" {!! $problems->attributes("l{$n}-credit") !!}>@include('books.partials.field-error', ['id' => "l{$n}-credit", 'class' => 'cell-error'])</td>
                <td class="c-contact"><label class="cell-label" for="l{{ $n }}-contact">Contact<span class="visually-hidden">, line {{ $n }}</span></label><select id="l{{ $n }}-contact" name="lines[{{ $n }}][contact]" data-field="contact" {!! $problems->attributes("l{$n}-contact") !!}>
                    <option value="">No contact</option>
                    @foreach ($contacts as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $row['contact'])>{{ $label }}</option>
                    @endforeach
                </select>@include('books.partials.field-error', ['id' => "l{$n}-contact", 'class' => 'cell-error'])</td>
                <td class="c-memo"><label class="cell-label" for="l{{ $n }}-memo">Line memo<span class="visually-hidden">, line {{ $n }}</span></label><textarea id="l{{ $n }}-memo" name="lines[{{ $n }}][memo]" rows="1" maxlength="255" data-field="memo">{{ $row['memo'] }}</textarea></td>
                <td class="c-remove"><button type="submit" class="remove-line" name="remove" value="{{ $n }}" formnovalidate data-remove-line>{{ Icon::svg('remove') }}<span class="visually-hidden" data-remove-name>Remove line {{ $n }}</span></button></td>
            </tr>
        @endforeach
    </tbody>
</table>
