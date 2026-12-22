@extends('anvil-ui::layouts.app')

{{--
    New expense (ExpensesController@create and @store; mockups/books-0.8: BM132 to BM143, and
    BM158 for the copy "Void and copy" opens).
      form           App\Http\Expenses\ExpenseForm: what is drawn in the fields
      placed         payment, lines, left (cents), unread: how much of the payment the lines place
      problems       App\Http\Books\Problems
      chart          every account, by id
      moneyAccounts  groups of the bank and card accounts
      lineAccounts   groups of the accounts a line may name
      vendors        list of [id, name]
      methods        method => words
      closedThrough  the lock date, or null
      copied         label, id, void_date, entry, note: the voided expense this one corrects, or null
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Choices')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')

@php
    $offered = array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $lineAccounts)));
    $moneyOffered = array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $moneyAccounts)));
    $sentMoney = $form->money === '' || in_array($form->money, $moneyOffered, true) ? null : $chart->get((int) $form->money);
    $allPlaced = $placed['left'] === 0 && $placed['payment'] > 0 && ! $placed['unread'];
    $nothingYet = $placed['payment'] === null && $placed['lines'] === 0 && ! $placed['unread'];
    $state = 'Lines add up to '.Settling::words($placed['lines']).': '.match (true) {
        $placed['left'] === null => 'give the amount of the payment.',
        $placed['left'] === 0 => 'nothing left to place.',
        $placed['left'] > 0 => Settling::words($placed['left']).' left to place.',
        default => Settling::words(-$placed['left']).' more than the payment.',
    }.($placed['unread'] ? ' A line\'s amount can\'t be read.' : '');
@endphp

@section('title', 'New expense')
@section('eyebrow', 'Expenses')
@section('heading', 'New expense')

@section('content')
    <p class="page-lead">A payment out of a bank or card account. Split it across several accounts when one payment covers several things; the lines must add up to the payment exactly.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The expense wasn\'t recorded.'])

        @if ($copied !== null)
            <div class="notice info" role="status"><strong>Copied from <a class="entry-no" href="{{ route('expenses.show', $copied['id']) }}">{{ $copied['label'] }}</a>,</strong> which was voided on <time datetime="{{ $copied['void_date'] }}">{{ Figures::words($copied['void_date']) }}</time> by <a class="entry-no" href="{{ route('journal.entry', $copied['entry']) }}">{{ $copied['entry']->number }}</a>. {{ $copied['note'] }}Change what was wrong, then record it: the copy is a new expense with a new number.</div>
        @endif

        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Expenses dated after it can be recorded.'])

        <form method="post" action="{{ route('expenses.store') }}" class="panel" novalidate aria-label="Expense">
            @csrf
            {{-- Enter in a field updates the totals: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="key" value="{{ $form->key }}">
            <input type="hidden" name="vendor_shown" value="{{ $form->vendorShown }}">
            <input type="hidden" name="filled" value="{{ $form->filled }}">
            @if ($form->copiedFrom !== null)
                <input type="hidden" name="copied_from" value="{{ $form->copiedFrom }}">
            @endif

            <div class="doc-head">
                <div class="field"><label for="x-date">Date</label><input type="date" id="x-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('x-date') !!}>@include('books.partials.field-error', ['id' => 'x-date'])</div>
                <div class="field"><label for="x-money">Paid from</label><select id="x-money" name="account" {!! $problems->attributes('x-money') !!}>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $moneyAccounts, 'chosen' => $form->money])
                    @if ($sentMoney !== null)
                        <optgroup label="As sent, not offered"><option value="{{ $sentMoney->id }}" selected>{{ Choices::accountLabel($sentMoney) }}</option></optgroup>
                    @endif
                </select>@include('books.partials.field-error', ['id' => 'x-money'])</div>
                <div class="field span-2"><label for="x-vendor">Vendor</label><select id="x-vendor" name="vendor" {!! $problems->attributesWithHelp('x-vendor') !!}>
                    <option value="">No vendor</option>
                    @foreach ($vendors as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="x-vendor-help">Optional: a bank fee or an owner's draw has none. Choosing one fills line 1 with its default account.</p>@include('books.partials.field-error', ['id' => 'x-vendor'])</div>
                <div class="field"><label for="x-method">Method</label><select id="x-method" name="method" {!! $problems->attributesWithHelp('x-method') !!}>
                    <option value="">Not given</option>
                    @foreach ($methods as $method => $label)
                        <option value="{{ $method }}" @selected($method === $form->method)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="x-method-help">A label only: nothing is charged or processed.</p>@include('books.partials.field-error', ['id' => 'x-method'])</div>
                <div class="field"><label for="x-ref">Reference</label><input id="x-ref" name="reference" maxlength="100" autocomplete="off" value="{{ $form->reference }}" {!! $problems->attributesWithHelp('x-ref') !!}><p class="help" id="x-ref-help">A check number, for example</p>@include('books.partials.field-error', ['id' => 'x-ref'])</div>
                <div class="field"><label for="x-amount">Amount</label><input class="amount-in" id="x-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $problems->attributes('x-amount') !!}>@include('books.partials.field-error', ['id' => 'x-amount'])</div>
                <div class="field span-2"><label for="x-memo">Memo</label><textarea id="x-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('x-memo') !!}>{{ $form->memo }}</textarea>@include('books.partials.field-error', ['id' => 'x-memo'])</div>
            </div>

            <h2 class="field-label">Where it goes</h2>
            <table class="doc-lines exp-lines">
                <caption class="visually-hidden">The lines: where the payment goes</caption>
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
                            <td class="c-account"><label class="cell-label" for="l{{ $n }}-account">Account<span class="visually-hidden">, line {{ $n }}</span></label><select id="l{{ $n }}-account" name="lines[{{ $n }}][account]" @if ($problems->field("l{$n}-account") !== null) aria-invalid="true" @endif @if ($described !== '') aria-describedby="{{ $described }}" @endif>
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
            <div @class(['balance-bar', 'ok' => $allPlaced, 'off' => ! $nothingYet && ! $allPlaced])>
                <dl>
                    <div class="fig"><dt>Payment</dt><dd>{{ $placed['payment'] === null ? '' : Settling::plain($placed['payment']) }}</dd></div>
                    <div class="fig"><dt>Lines</dt><dd>{{ Settling::plain($placed['lines']) }}</dd></div>
                    <div class="fig"><dt>Left to place</dt><dd>{{ $placed['left'] === null ? '' : Settling::plain($placed['left']) }}</dd></div>
                </dl>
                <p class="state">{{ Icon::svg($allPlaced ? 'check' : 'alert') }}<span>{{ $nothingYet ? 'No amounts yet.' : $state }}</span></p>
            </div>
            <p class="server-note">Worked out by Anvil Books when you choose Update totals or Record the expense, never by the browser.</p>

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record the expense</button>
                <a class="button secondary" href="{{ route('expenses') }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.</p>
        </form>

        <section class="panel" aria-labelledby="x-words">
            <div class="panel-heading"><div><p class="eyebrow">Words</p><h2 id="x-words">Lines and accounts</h2></div></div>
            <ul class="defs">
                <li><strong>A line</strong> is an account and an amount. One line is the whole payment; "Add a line" splits it. A line may be a minus (a returned core, a discount on the charge), but never $0.00, and the payment stays above $0.00.</li>
                <li><strong>An account that is not an expense</strong> (a tool bought, a loan's principal, an owner's draw, a bill on payables) is allowed, and the line says so: it does not lower profit.</li>
                <li>Money between your own accounts, such as paying the card, is a transfer. Sales tax you collected is paid with Record a payment under Sales tax.</li>
            </ul>
        </section>
    </div>
@endsection
