@extends('anvil-ui::layouts.app')

{{--
    A new transfer, and "Pay this card" (TransfersController; mockups/books-0.8, BM167 to BM169).
      form           App\Http\Expenses\TransferForm: what is drawn in the fields
      problems       App\Http\Books\Problems
      chart          every account, by id
      moneyAccounts  groups of the bank and card accounts
      closedThrough  the lock date, or null
      card           the card it pays, or null
      owed           what the card is owed on the date shown (Money), or null
      shownOn        that date in words, or null
--}}

@use('App\Http\Books\Choices')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')

@php
    $title = $card === null ? 'Transfer' : 'Pay this card';
    $moneyOffered = array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $moneyAccounts)));
    $back = $card === null ? route('expenses.transfers') : route('accounts.card', $card);
@endphp

@section('title', $title)
@section('eyebrow', $card === null ? 'Expenses' : ExpenseWords::account($card))
@section('heading', $title)

@section('content')
    <p class="page-lead">Money moved between two of your own bank or card accounts. It is not an expense: it names no vendor and has no lines.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The transfer wasn\'t recorded.'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Transfers dated after it can be recorded.'])

        <form method="post" action="{{ route('expenses.transfers.store') }}" class="panel" novalidate aria-label="Transfer">
            @csrf
            {{-- The first button of a form is the one Enter presses: the totals on a card's, the question on the plain form, which has none. --}}
            <button type="submit" name="action" value="{{ $card === null ? 'record' : 'totals' }}" hidden tabindex="-1">{{ $card === null ? 'Record the transfer' : 'Update totals' }}</button>
            <input type="hidden" name="key" value="{{ $form->key }}">
            @if ($card !== null)
                <input type="hidden" name="card" value="{{ $form->card }}">
                <input type="hidden" name="balance_shown" value="{{ $form->balanceShown }}">
                <input type="hidden" name="filled" value="{{ $form->filled }}">
            @endif

            <div class="doc-head">
                <div class="field"><label for="t-date">Date</label><input type="date" id="t-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('t-date') !!}>@include('books.partials.field-error', ['id' => 't-date'])</div>
                @foreach ([['t-from', 'from', 'From', $form->from], ['t-to', 'to', 'To', $form->to]] as [$id, $field, $label, $chosen])
                    @php($sent = $chosen === '' || in_array($chosen, $moneyOffered, true) ? null : $chart->get((int) $chosen))
                    <div class="field"><label for="{{ $id }}">{{ $label }}</label><select id="{{ $id }}" name="{{ $field }}" {!! $problems->attributes($id) !!}>
                        <option value="">Choose an account</option>
                        @include('expenses.partials.options', ['groups' => $moneyAccounts, 'chosen' => $chosen])
                        @if ($sent !== null)
                            <optgroup label="As sent, not offered"><option value="{{ $sent->id }}" selected>{{ Choices::accountLabel($sent) }}</option></optgroup>
                        @endif
                    </select>@include('books.partials.field-error', ['id' => $id])</div>
                @endforeach
                <div class="field"><label for="t-amount">Amount</label><input class="amount-in" id="t-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $card === null || $shownOn === null ? $problems->attributes('t-amount') : $problems->attributesWithHelp('t-amount') !!}>@if ($card !== null && $shownOn !== null)<p class="help" id="t-amount-help">@if ($form->filled === '')Nothing was owed on {{ $shownOn }}, so no amount is filled in.@elseif ($form->amount === $form->filled)Filled in as {{ $form->filled }}, the balance on {{ $shownOn }}. Change it to pay another amount.@else{{ "Filled in as {$form->filled}, the balance on {$shownOn}; changed here." }}@endif</p>@endif @include('books.partials.field-error', ['id' => 't-amount'])</div>
                <div class="field"><label for="t-ref">Reference</label><input id="t-ref" name="reference" maxlength="100" autocomplete="off" value="{{ $form->reference }}" {!! $problems->attributes('t-ref') !!}>@include('books.partials.field-error', ['id' => 't-ref'])</div>
                <div class="field span-2"><label for="t-memo">Memo</label><textarea id="t-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('t-memo') !!}>{{ $form->memo }}</textarea>@include('books.partials.field-error', ['id' => 't-memo'])</div>
            </div>
            @if ($card !== null)
                <div class="panel-inset stack-sm">
                    <div class="field"><label for="t-on">Pay the balance owed on</label><input type="date" id="t-on" name="balance_on" value="{{ $form->balanceOn }}" {!! $problems->attributesWithHelp('t-on') !!}><p class="help" id="t-on-help">Usually the statement's closing date. Update totals fills the amount from it.</p>@include('books.partials.field-error', ['id' => 't-on'])</div>
                    @if ($owed !== null)
                        <dl class="figure-rows"><div><dt>Owed on <time datetime="{{ $form->balanceShown }}">{{ $shownOn }}</time>@if ($form->filled !== '' && $form->amount === $form->filled), filled in as the amount @endif</dt><dd>{{ Figures::money($owed) }}</dd></div></dl>
                    @endif
                </div>
            @endif

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record the transfer</button>
                @if ($card !== null)<button type="submit" class="button secondary" name="action" value="totals">Update totals</button>@endif
                <a class="button secondary" href="{{ $back }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is. A receipt can be added on its page once it is recorded.</p>
        </form>
    </div>
@endsection
