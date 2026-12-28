{{--
    The lines of a form for money out: an account, an amount and a memo each, "Add a line" and
    "Update totals" (mockups/books-0.8, BM132 to BM143, BM164 and BM173). After a line is added
    or taken away the focus starts in the account of the line that is there now (autofocus, so it
    needs no script), and a person at the keyboard goes on from it.
      form          App\Http\Expenses\ExpenseForm
      problems      App\Http\Books\Problems
      chart         every account, by id
      lineAccounts  groups of the accounts a line may name
      caption       what the table is, for a screen reader
--}}
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Choices')
@use('App\Http\Expenses\ExpenseWords')
@php
    $offered = array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $lineAccounts)));
@endphp
<table class="doc-lines exp-lines">
    <caption class="visually-hidden">{{ $caption }}</caption>
    <thead><tr><th scope="col" class="w-line"><span class="visually-hidden">Line</span></th><th scope="col" class="w-exp-account">Account</th><th scope="col" class="w-line-amount">Amount</th><th scope="col">Line memo</th><th scope="col" class="w-remove"><span class="visually-hidden">Remove</span></th></tr></thead>
    <tbody>
        @foreach ($form->rows as $row)
            @php
                $n = $loop->iteration;
                $account = $chart->get((int) $row['account']);
                $kind = ExpenseWords::lineKind($account);
                $described = implode(' ', array_filter([$kind === null ? null : "l{$n}-kind", $problems->field("l{$n}-account") === null ? null : "l{$n}-account-error"]));
            @endphp
            <tr @if ($problems->lineIsBad($n)) class="bad" @endif>
                <td class="line-no"><span aria-hidden="true">{{ $n }}</span><span class="visually-hidden">Line {{ $n }}</span></td>
                <td class="c-account"><label class="cell-label" for="l{{ $n }}-account">Account<span class="visually-hidden">, line {{ $n }}</span></label><select id="l{{ $n }}-account" name="lines[{{ $n }}][account]" @if ($account?->isRetired()) class="of-retired" @endif @if ($problems->field("l{$n}-account") !== null) aria-invalid="true" @endif @if ($described !== '') aria-describedby="{{ $described }}" @endif @if ($form->startAt === $n) autofocus @endif>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $lineAccounts, 'chosen' => $row['account']])
                    @if ($account !== null && ! in_array($row['account'], $offered, true))
                        <optgroup label="As sent, not offered"><option value="{{ $account->id }}" selected>{{ Choices::accountLabel($account) }}</option></optgroup>
                    @endif
                </select>@if ($kind !== null)@include('expenses.partials.line-kind', ['words' => $kind, 'id' => "l{$n}-kind"])@endif @include('books.partials.field-error', ['id' => "l{$n}-account", 'class' => 'cell-error'])</td>
                <td class="c-line-amount"><label class="cell-label" for="l{{ $n }}-amount">Amount<span class="visually-hidden">, line {{ $n }}</span></label><input class="amount-in" id="l{{ $n }}-amount" name="lines[{{ $n }}][amount]" inputmode="decimal" autocomplete="off" value="{{ $row['amount'] }}" {!! $problems->attributes("l{$n}-amount") !!}>@include('books.partials.field-error', ['id' => "l{$n}-amount", 'class' => 'cell-error'])</td>
                <td class="c-line-memo"><label class="cell-label" for="l{{ $n }}-memo">Line memo<span class="visually-hidden">, line {{ $n }}</span></label><textarea id="l{{ $n }}-memo" name="lines[{{ $n }}][memo]" rows="1" maxlength="255" {!! $problems->attributes("l{$n}-memo") !!}>{{ $row['memo'] }}</textarea>@include('books.partials.field-error', ['id' => "l{$n}-memo", 'class' => 'cell-error'])</td>
                <td class="c-remove"><button type="submit" class="remove-line" name="remove" value="{{ $n }}" formnovalidate>{{ Icon::svg('remove') }}<span class="visually-hidden">Remove line {{ $n }}</span></button></td>
            </tr>
        @endforeach
    </tbody>
</table>

<div class="lines-actions">
    <button type="submit" class="button secondary small" name="action" value="add">{{ Icon::svg('plus') }}<span>Add a line</span></button>
    <button type="submit" class="button secondary small" name="action" value="totals">Update totals</button>
</div>
