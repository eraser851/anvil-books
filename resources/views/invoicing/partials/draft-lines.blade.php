{{--
    The lines of an invoice being written as a table of fields (mockups/books-0.7, invoice-draft):
    on a draft and on an estimate's draft (estimates.drafts.form), whose descriptions wrap, and on a
    schedule that makes an invoice (recurring.schedules.form), whose descriptions are one line.
      form      App\Http\Sales\InvoiceForm
      problems  App\Http\Books\Problems
      accounts  list of [id, label]: the income accounts
      items     list of [id, label]
      hasItems  whether any item exists (the item list is offered)
      taxShown  whether lines offer the Taxable choice
      amounts   each line's amount in cents, or null while it is not worked out
      wraps     whether a description is a box that grows with its words, not one line
--}}
@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
<table class="doc-lines">
    <caption class="visually-hidden">The lines</caption>
    <thead><tr><th scope="col" class="w-line"><span class="visually-hidden">Line</span></th><th scope="col">{{ $hasItems ? 'Item and description' : 'Description' }}</th><th scope="col" class="w-qty">Quantity</th><th scope="col" class="w-price">Unit price</th><th scope="col" class="w-account">Account</th>@if ($taxShown)<th scope="col" class="w-tax">Taxable</th>@endif<th scope="col" class="w-amount">Amount</th><th scope="col" class="w-remove"><span class="visually-hidden">Remove</span></th></tr></thead>
    <tbody>
        @foreach ($form->rows as $row)
            @php
                $n = $loop->iteration;
                $amount = $amounts[$n - 1] ?? null;
            @endphp
            <tr @if ($problems->lineIsBad($n)) class="bad" @endif>
                <td class="line-no"><span aria-hidden="true">{{ $n }}</span><span class="visually-hidden">Line {{ $n }}</span></td>
                <td class="c-desc">
                    <input type="hidden" name="lines[{{ $n }}][shown_item]" value="{{ $row['shown_item'] }}">
                    @if ($hasItems || $row['item'] !== '')
                        <label class="cell-label" for="d{{ $n }}-item">Item<span class="visually-hidden">, line {{ $n }}</span></label><select id="d{{ $n }}-item" name="lines[{{ $n }}][item]" {!! $problems->attributes("d{$n}-item") !!}>
                            <option value="">No item: type the line</option>
                            @foreach ($items as [$id, $label])
                                <option value="{{ $id }}" @selected((string) $id === $row['item'])>{{ $label }}</option>
                            @endforeach
                        </select>@include('books.partials.field-error', ['id' => "d{$n}-item", 'class' => 'cell-error'])
                    @endif
                    <label class="cell-label" for="d{{ $n }}-desc">Description<span class="visually-hidden">, line {{ $n }}</span></label>@if ($wraps ?? false)<textarea id="d{{ $n }}-desc" name="lines[{{ $n }}][description]" rows="1" maxlength="2000" {!! $problems->attributes("d{$n}-desc") !!}>{{ $row['description'] }}</textarea>@else<input id="d{{ $n }}-desc" name="lines[{{ $n }}][description]" maxlength="2000" value="{{ $row['description'] }}" {!! $problems->attributes("d{$n}-desc") !!}>@endif @include('books.partials.field-error', ['id' => "d{$n}-desc", 'class' => 'cell-error'])
                </td>
                <td class="c-qty"><label class="cell-label" for="d{{ $n }}-qty">Quantity<span class="visually-hidden">, line {{ $n }}</span></label><input class="amount-in qty-in" id="d{{ $n }}-qty" name="lines[{{ $n }}][quantity]" inputmode="decimal" autocomplete="off" value="{{ $row['quantity'] }}" {!! $problems->attributes("d{$n}-qty") !!}>@include('books.partials.field-error', ['id' => "d{$n}-qty", 'class' => 'cell-error'])</td>
                <td class="c-price"><label class="cell-label" for="d{{ $n }}-price">Unit price<span class="visually-hidden">, line {{ $n }}</span></label><input class="amount-in" id="d{{ $n }}-price" name="lines[{{ $n }}][unit_price]" inputmode="decimal" autocomplete="off" value="{{ $row['price'] }}" {!! $problems->attributes("d{$n}-price") !!}>@include('books.partials.field-error', ['id' => "d{$n}-price", 'class' => 'cell-error'])</td>
                <td class="c-account"><label class="cell-label" for="d{{ $n }}-account">Account<span class="visually-hidden">, line {{ $n }}</span></label><select id="d{{ $n }}-account" name="lines[{{ $n }}][account]" {!! $problems->attributes("d{$n}-account") !!}>
                    <option value="">Choose an account</option>
                    @foreach ($accounts as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $row['account'])>{{ $label }}</option>
                    @endforeach
                </select>@include('books.partials.field-error', ['id' => "d{$n}-account", 'class' => 'cell-error'])</td>
                @if ($taxShown)
                    <td class="c-tax"><label class="choice"><input type="checkbox" id="d{{ $n }}-tax" name="lines[{{ $n }}][taxable]" value="1" @checked($row['taxable']) {!! $problems->attributes("d{$n}-tax") !!}> Taxable<span class="visually-hidden">, line {{ $n }}</span></label>@include('books.partials.field-error', ['id' => "d{$n}-tax", 'class' => 'cell-error'])</td>
                @endif
                <td class="c-amount-out"><span class="cell-label" aria-hidden="true">Amount</span>@if ($amount !== null){{ ($amount < 0 ? Money::MINUS : '').Money::ofMinor($amount)->plain() }}@else<span class="muted-cell">Not worked out</span>@endif</td>
                <td class="c-remove"><button type="submit" class="remove-line" name="remove" value="{{ $n }}" formnovalidate>{{ Icon::svg('remove') }}<span class="visually-hidden">Remove line {{ $n }}</span></button></td>
            </tr>
        @endforeach
    </tbody>
</table>
