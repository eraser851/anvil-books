@extends('anvil-ui::layouts.app')

{{--
    A credit note on one invoice (CreditNotesController; mockups/books-0.7: credit-note-form,
    credit-note-over).
      invoice       App\Models\Invoice
      form          App\Http\Sales\InvoiceForm: the lines as typed
      date, reason  as typed; key: the form's request key
      problems      App\Http\Books\Problems
      preview       CreditNotes::preview(), or null before the lines can be worked out
      blocked       the refusals that stop any credit note on it (carried in, void, written off)
      open          its open balance on the date
      percent       the invoice's rate as a percent ("8"), or null
      taxShown      whether lines offer the Taxable choice (the invoice charged a rate)
      accounts, items  lists of [id, label]
      closedThrough the lock date, or null
--}}

@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $number = $invoice->number;
    $figures = $preview['figures'] ?? null;
    $amounts = $figures === null ? [] : array_column($preview['lines'], 'amount_minor');
    $rows = $form->rowOfLine();
    $amountOfRow = [];
    foreach ($rows as $line => $row) {
        $amountOfRow[$row] = $amounts[$line - 1] ?? null;
    }
@endphp

@section('title', 'Credit note on '.$number)
@section('eyebrow', 'Invoice '.$number)
@section('heading', 'Credit note on '.$number)

@section('content')
    <p class="page-lead">A <span class="term">credit note</span> lowers what a customer owes on one invoice, for a change after the fact: a return, a price lowered, part of the work not done. It is issued at once, with its own number.</p>
    <div class="stack-lg">
        @if ($blocked !== [])
            <section class="panel empty-state" aria-labelledby="cn-none">
                <p><strong id="cn-none">{{ $number }} takes no credit note</strong></p>
                @foreach ($blocked as $refusal)
                    <p>{{ $refusal->sentence }}</p>
                @endforeach
                <div class="cluster"><a class="button secondary" href="{{ route('sales.invoice', $invoice) }}">Back to {{ $number }}</a></div>
            </section>
        @else
            @include('books.partials.problems', ['title' => 'The credit note wasn\'t issued.'])
            @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'A credit note is dated after it.'])

            <form method="post" action="{{ route('sales.credit-notes.store', $invoice) }}" class="panel" novalidate aria-label="Credit note">
                @csrf
                {{-- Enter in a field works the totals out again: the first button of a form is the one Enter presses. --}}
                <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
                <input type="hidden" name="key" value="{{ $key }}">
                <dl class="entry-facts">
                    <div><dt>Customer</dt><dd>{{ $invoice->bill_to_name }}</dd></div>
                    <div><dt>Invoice total</dt><dd>{{ Settling::words((int) $invoice->total_minor) }}</dd></div>
                    <div><dt>Its tax</dt><dd>{{ Settling::words((int) $invoice->tax_minor) }}@if ($percent !== null) at <span class="rate">{{ $percent }}%</span>@endif</dd></div>
                    <div><dt>Open balance</dt><dd>{{ Settling::words($open) }}</dd></div>
                </dl>
                <div class="form-grid">
                    <div class="field"><label for="c-date">Date</label><input type="date" id="c-date" name="date" value="{{ $date }}" {!! $problems->attributes('c-date') !!}>@include('books.partials.field-error', ['id' => 'c-date'])</div>
                    <div class="field span-all"><label for="c-reason">Reason</label><textarea id="c-reason" name="reason" rows="2" maxlength="500" {!! $problems->attributesWithHelp('c-reason') !!}>{{ $reason }}</textarea><p class="help" id="c-reason-help">Printed on the credit note.</p>@include('books.partials.field-error', ['id' => 'c-reason'])</div>
                </div>

                <table class="doc-lines">
                    <caption class="visually-hidden">The lines</caption>
                    <thead><tr><th scope="col" class="w-line"><span class="visually-hidden">Line</span></th><th scope="col">{{ $items !== [] ? 'Item and description' : 'Description' }}</th><th scope="col" class="w-qty">Quantity</th><th scope="col" class="w-price">Unit price</th><th scope="col" class="w-account">Account</th>@if ($taxShown)<th scope="col" class="w-tax">Taxable</th>@endif<th scope="col" class="w-amount">Amount</th><th scope="col" class="w-remove"><span class="visually-hidden">Remove</span></th></tr></thead>
                    <tbody>
                        @foreach ($form->rows as $row)
                            @php
                                $n = $loop->iteration;
                                $amount = $amountOfRow[$n] ?? null;
                            @endphp
                            <tr @if ($problems->lineIsBad($n)) class="bad" @endif>
                                <td class="line-no"><span aria-hidden="true">{{ $n }}</span><span class="visually-hidden">Line {{ $n }}</span></td>
                                <td class="c-desc">
                                    <input type="hidden" name="lines[{{ $n }}][shown_item]" value="{{ $row['shown_item'] }}">
                                    @if ($items !== [] || $row['item'] !== '')
                                        <label class="cell-label" for="d{{ $n }}-item">Item<span class="visually-hidden">, line {{ $n }}</span></label><select id="d{{ $n }}-item" name="lines[{{ $n }}][item]" {!! $problems->attributes("d{$n}-item") !!}>
                                            <option value="">No item: type the line</option>
                                            @foreach ($items as [$id, $label])
                                                <option value="{{ $id }}" @selected((string) $id === $row['item'])>{{ $label }}</option>
                                            @endforeach
                                        </select>@include('books.partials.field-error', ['id' => "d{$n}-item", 'class' => 'cell-error'])
                                    @endif
                                    <label class="cell-label" for="d{{ $n }}-desc">Description<span class="visually-hidden">, line {{ $n }}</span></label><input id="d{{ $n }}-desc" name="lines[{{ $n }}][description]" maxlength="2000" value="{{ $row['description'] }}" {!! $problems->attributes("d{$n}-desc") !!}>@include('books.partials.field-error', ['id' => "d{$n}-desc", 'class' => 'cell-error'])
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
                                <td class="c-amount-out"><span class="cell-label" aria-hidden="true">Amount</span>@if ($amount !== null){{ Settling::plain((int) $amount) }}@else<span class="muted-cell">Not worked out</span>@endif</td>
                                <td class="c-remove"><button type="submit" class="remove-line" name="remove" value="{{ $n }}" formnovalidate>{{ Icon::svg('remove') }}<span class="visually-hidden">Remove line {{ $n }}</span></button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <div class="lines-actions">
                    <button type="submit" class="button secondary small" name="action" value="add">{{ Icon::svg('plus') }}<span>Add a line</span></button>
                    <button type="submit" class="button secondary small" name="action" value="totals">Update totals</button>
                </div>

                @if ($figures !== null)
                    <dl class="figure-rows doc-totals" aria-live="polite">
                        <div><dt>Subtotal</dt><dd>{{ Settling::plain($figures->subtotalMinor) }}</dd></div>
                        @if ($figures->taxableMinor === 0 || $percent === null)
                            <div class="note-fig"><dt>Sales tax: none, {{ $percent === null ? $number.' charged no sales tax' : 'no line is taxable' }}</dt><dd>0.00</dd></div>
                        @else
                            <div><dt>Sales tax <span class="rate">{{ $percent }}%</span> on {{ Settling::words($figures->taxableMinor) }}, the invoice's rate</dt><dd>{{ Settling::plain((int) $preview['tax']) }}</dd></div>
                        @endif
                        <div class="total-fig"><dt>Total credit</dt><dd>{{ Settling::plain((int) $preview['total']) }}</dd></div>
                    </dl>
                    <p class="server-note">Worked out by Anvil Books when you choose Update totals: each line rounded to the cent, then the tax once, at the invoice's rate.</p>
                    <ul class="defs">
                        @if ($preview['takes_all_taxable'])
                            <li><strong>Tax capped.</strong> This takes all of {{ $number }}'s taxable amount not yet credited, so its tax is exactly the tax not yet credited: <strong>{{ Settling::words((int) $preview['tax']) }}</strong>, at the invoice's rate.</li>
                        @endif
                        @if ($preview['refusals'] === [] && $preview['total'] > 0)
                            <li>Issued, it is applied to {{ $number }} at once{{ $preview['applied'] > 0 ? ': the open balance goes from '.Settling::words($open).' to '.Settling::words($open - (int) $preview['applied']).'.' : '.' }}@if ($preview['total'] > $preview['applied']) {{ Settling::words((int) $preview['total'] - (int) $preview['applied']) }} more than is open becomes {{ $invoice->bill_to_name }}'s credit.@endif</li>
                        @endif
                        @foreach ($preview['refusals'] as $refusal)
                            @if ($refusal->reason === \App\Ledger\Reasons::CREDIT_NOTE_OVER_INVOICE && ! $problems->any())
                                <li><strong>Larger than the invoice.</strong> {{ $refusal->sentence }}</li>
                            @endif
                        @endforeach
                        <li>It can't be edited after; a mistake is corrected by voiding it.</li>
                    </ul>
                @endif

                <div class="cluster form-actions">
                    <button type="submit" class="button primary" name="action" value="issue">Issue the credit note</button>
                    <a class="button secondary" href="{{ route('sales.invoice', $invoice) }}">Cancel</a>
                </div>
                <p class="help">Next, one question says what will be issued and what it posts, before anything is.</p>
            </form>
        @endif
    </div>
@endsection
