@extends('anvil-ui::layouts.app')

{{--
    New expense (ExpensesController@create and @store; mockups/books-0.8: BM132 to BM143, and
    BM158 for the copy "Void and copy" opens), and Record a refund, the same form turned around
    (RefundsController; BM164 and BM165).
      words          App\Http\Expenses\FormWords: what the form says for its kind
      form           App\Http\Expenses\ExpenseForm: what is drawn in the fields
      placed         payment, lines, left (cents), unread: how much of the payment the lines place
      problems       App\Http\Books\Problems
      chart          every account, by id
      moneyAccounts  groups of the bank and card accounts
      lineAccounts   groups of the accounts a line may name
      vendors        list of [id, name]
      methods        method => words
      closedThrough  the lock date, or null
      copied         label, id, void_date, entry, note, receipts: the voided expense this one corrects, or null
      refundable     list of [id, words]: the expenses a refund may name; null on an expense
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Choices')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $moneyOffered = array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $moneyAccounts)));
    $sentMoney = $form->money === '' || in_array($form->money, $moneyOffered, true) ? null : $chart->get((int) $form->money);
    $amountWord = strtolower($words['amount']);
    $allPlaced = $placed['left'] === 0 && $placed['payment'] > 0 && ! $placed['unread'];
    $nothingYet = $placed['payment'] === null && $placed['lines'] === 0 && ! $placed['unread'];
    $state = 'Lines add up to '.Settling::words($placed['lines']).': '.match (true) {
        $placed['left'] === null => "give the amount of the {$amountWord}.",
        $placed['left'] === 0 => 'nothing left to place.',
        $placed['left'] > 0 => Settling::words($placed['left']).' left to place.',
        default => Settling::words(-$placed['left'])." more than the {$amountWord}.",
    }.($placed['unread'] ? ' A line\'s amount can\'t be read.' : '');
@endphp

@section('title', $words['title'])
@section('eyebrow', 'Expenses')
@section('heading', $words['title'])

@section('content')
    <p class="page-lead">{{ $words['lead'] }}</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => $words['refused']])

        @if ($copied !== null)
            <div class="notice info" role="status"><strong>Copied from <a class="entry-no" href="{{ route('expenses.show', $copied['id']) }}">{{ $copied['label'] }}</a>,</strong> which was voided on <time datetime="{{ $copied['void_date'] }}">{{ Figures::words($copied['void_date']) }}</time> by <a class="entry-no" href="{{ route('journal.entry', $copied['entry']) }}">{{ $copied['entry']->number }}</a>. {{ $copied['note'] }}Change what was wrong, then record it: the copy is a new expense with a new number.</div>
        @endif

        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => $words['lock']])

        <form method="post" action="{{ route($words['store']) }}" class="panel" novalidate aria-label="{{ $words['form'] }}">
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
                <div class="field"><label for="x-money">{{ $words['account'] }}</label><select id="x-money" name="account" {!! $problems->attributes('x-money') !!}>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $moneyAccounts, 'chosen' => $form->money])
                    @if ($sentMoney !== null)
                        <optgroup label="As sent, not offered"><option value="{{ $sentMoney->id }}" selected>{{ Choices::accountLabel($sentMoney) }}</option></optgroup>
                    @endif
                </select>@include('books.partials.field-error', ['id' => 'x-money'])</div>
                <div class="field span-2"><label for="x-vendor">Vendor</label><select id="x-vendor" name="vendor" {!! $problems->attributesWithHelp('x-vendor') !!}>
                    <option value="">{{ $words['no_vendor'] }}</option>
                    @foreach ($vendors as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="x-vendor-help">{{ $words['vendor_help'] }}</p>@include('books.partials.field-error', ['id' => 'x-vendor'])</div>
                <div class="field"><label for="x-method">Method</label><select id="x-method" name="method" {!! $problems->attributesWithHelp('x-method') !!}>
                    <option value="">Not given</option>
                    @foreach ($methods as $method => $label)
                        <option value="{{ $method }}" @selected($method === $form->method)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="x-method-help">A label only: nothing is charged or processed.</p>@include('books.partials.field-error', ['id' => 'x-method'])</div>
                <div class="field"><label for="x-ref">Reference</label><input id="x-ref" name="reference" maxlength="100" autocomplete="off" value="{{ $form->reference }}" {!! $problems->attributesWithHelp('x-ref') !!}><p class="help" id="x-ref-help">A check number, for example</p>@include('books.partials.field-error', ['id' => 'x-ref'])</div>
                <div class="field"><label for="x-amount">Amount</label><input class="amount-in" id="x-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $problems->attributes('x-amount') !!}>@include('books.partials.field-error', ['id' => 'x-amount'])</div>
                @if ($refundable !== null)
                    <div class="field span-2"><label for="x-refunds">The expense it refunds</label><select id="x-refunds" name="refunds" {!! $problems->attributesWithHelp('x-refunds') !!}>
                        <option value="">None: a refund on its own</option>
                        @foreach ($refundable as [$id, $label])
                            <option value="{{ $id }}" @selected((string) $id === $form->more['refunds'])>{{ $label }}</option>
                        @endforeach
                    </select><p class="help" id="x-refunds-help">{{ $form->vendor === '' ? 'The vendor' : collect($vendors)->firstWhere(0, (int) $form->vendor)[1] ?? 'The vendor' }}'s expenses, not void. A refund linked to one can be at most its amount less refunds already linked.</p>@include('books.partials.field-error', ['id' => 'x-refunds'])</div>
                @endif
                <div class="field span-2"><label for="x-memo">Memo</label><textarea id="x-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('x-memo') !!}>{{ $form->memo }}</textarea>@include('books.partials.field-error', ['id' => 'x-memo'])</div>
            </div>

            <h2 class="field-label">{{ $words['lines'] }}</h2>
            @include('expenses.partials.lines', ['caption' => $words['caption']])
            <div @class(['balance-bar', 'ok' => $allPlaced, 'off' => ! $nothingYet && ! $allPlaced])>
                <dl>
                    <div class="fig"><dt>{{ $words['amount'] }}</dt><dd>@if ($placed['payment'] === null)<span aria-hidden="true">—</span><span class="visually-hidden">No amount yet</span>@else{{ Settling::plain($placed['payment']) }}@endif</dd></div>
                    <div class="fig"><dt>Lines</dt><dd>{{ Settling::plain($placed['lines']) }}</dd></div>
                    <div class="fig"><dt>Left to place</dt><dd>@if ($placed['left'] === null)<span aria-hidden="true">—</span><span class="visually-hidden">No amount yet</span>@else{{ Settling::plain($placed['left']) }}@endif</dd></div>
                </dl>
                <p class="state">{{ Icon::svg($allPlaced ? 'check' : 'alert') }}<span>{{ $nothingYet ? 'No amounts yet.' : $state }}</span></p>
            </div>
            <p class="server-note">Worked out when you choose Update totals or {{ $words['button'] }}.</p>

            @if ($copied !== null && $copied['receipts'] !== [])
                <fieldset class="kept-receipts">
                    <legend>Receipts of {{ $copied['label'] }} to keep with the copy too</legend>
                    @foreach ($copied['receipts'] as $receipt)
                        <label class="choice"><input type="checkbox" name="keep[]" value="{{ $receipt->id }}" @checked(in_array($receipt->id, $form->kept, true))> <span>{{ $receipt->name }}</span></label>
                    @endforeach
                    <p class="help">{{ $copied['label'] }} keeps its own receipts either way.</p>
                </fieldset>
            @endif

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">{{ $words['button'] }}</button>
                <a class="button secondary" href="{{ $copied !== null ? route('expenses.show', $copied['id']) : route('expenses') }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is.@if ($refundable === null) Its receipts are chosen there, on the last step.@else A receipt can be added on its page once it is recorded.@endif</p>
        </form>

        @if ($refundable === null)
        <section class="panel" aria-labelledby="x-words">
            <div class="panel-heading"><div><h2 id="x-words">Lines and accounts</h2></div></div>
            <ul class="defs">
                <li><strong>A line</strong> is an account and an amount. One line is the whole payment; "Add a line" splits it. A line may be a minus (a returned core, a discount on the charge), but never $0.00, and the payment stays above $0.00.</li>
                <li><strong>An account that is not an expense</strong> (a tool bought, a loan's principal, an owner's draw, a bill on payables) is allowed, and the line says so: it does not lower profit.</li>
                <li>Money between your own accounts, such as paying the card, is a <a href="{{ route('expenses.transfers.create') }}">transfer</a>. Sales tax you collected is paid with <a href="{{ route('sales.tax.payments.create') }}">Record a payment</a> under Sales tax. Money a vendor pays back is <a href="{{ route('expenses.refunds.create') }}">Record a refund</a>.</li>
            </ul>
        </section>
        @endif
    </div>
@endsection
