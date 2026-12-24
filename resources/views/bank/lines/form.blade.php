@extends('anvil-ui::layouts.app')

{{--
    Typing a bank line from a statement (TypedLinesController; mockups/books-0.9, type-line).
      form      App\Http\Banking\TypedLineForm
      accounts  list of App\Models\LedgerAccount with a bank start
      problems  App\Http\Books\Problems
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\TypedLineForm')

@section('title', 'Type a bank line')
@section('eyebrow', 'Bank')
@section('heading', 'Type a bank line')

@section('content')
    <p class="page-lead">For an account with no file, or one line a file left out. Copy it from the statement as it is printed.</p>
    <div class="stack-lg bank">
        @if (($news = session('bank_typed')) !== null)
            <div class="notice {{ $news['again'] ? 'info' : 'success' }}" role="status"><strong>{{ $news['again'] ? 'This form was sent already.' : 'The line is added.' }}</strong> <p>{{ $news['again'] ? 'The line was added once. ' : '' }}<a href="{{ route('bank.imports.show', $news['id']) }}">See it</a>, or type the next.</p></div>
        @endif
        @include('books.partials.problems', ['title' => 'The line wasn\'t added.'])
        @if ($accounts === [])
            <section class="panel" aria-labelledby="y-none">
                <div class="panel-heading"><div><p class="eyebrow">First</p><h2 id="y-none">No account is started yet</h2></div></div>
                <p>An account's bank lines are kept from its bank start on, so a line can be typed once the account has one.</p>
                <div class="cluster form-actions"><a class="button primary" href="{{ route('bank') }}">Start an account</a></div>
            </section>
        @else
            <form method="post" action="{{ route('bank.lines.store') }}" class="panel" novalidate aria-label="Type a bank line">
                @csrf
                <input type="hidden" name="key" value="{{ $form->key }}">
                <div class="doc-head">
                    <div class="field"><label for="y-account">Account</label><select id="y-account" name="account" {!! $problems->attributes('y-account') !!}>
                        @if (count($accounts) > 1 || $form->account !== '' || $problems->field('y-account') !== null)<option value="">Choose an account</option>@endif
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}" @selected((string) $account->id === $form->account)>{{ BankPages::account($account) }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => 'y-account'])</div>
                    <div class="field"><label for="y-date">Date</label><input type="date" id="y-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('y-date') !!}>@include('books.partials.field-error', ['id' => 'y-date'])</div>
                    <div class="field"><label for="y-way">Which way</label><select id="y-way" name="way" {!! $problems->attributesWithHelp('y-way') !!}>
                        <option value="">Choose</option>
                        <option value="{{ TypedLineForm::IN }}" @selected($form->way === TypedLineForm::IN)>Money in</option>
                        <option value="{{ TypedLineForm::OUT }}" @selected($form->way === TypedLineForm::OUT)>Money out</option>
                    </select><p class="help" id="y-way-help">On a card, a charge is money out.</p>@include('books.partials.field-error', ['id' => 'y-way'])</div>
                    <div class="field"><label for="y-amount">Amount</label><input class="amount-in" id="y-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $problems->attributes('y-amount') !!}>@include('books.partials.field-error', ['id' => 'y-amount'])</div>
                    <div class="field"><label for="y-check">Check number</label><input id="y-check" name="check" autocomplete="off" value="{{ $form->check }}" {!! $problems->attributesWithHelp('y-check') !!}><p class="help" id="y-check-help">If it has one.</p>@include('books.partials.field-error', ['id' => 'y-check'])</div>
                    <div class="field span-2"><label for="y-words">The bank's words</label><input id="y-words" name="words" autocomplete="off" value="{{ $form->words }}" {!! $problems->attributesWithHelp('y-words') !!}><p class="help" id="y-words-help">As printed. This line can be taken off, never edited.</p>@include('books.partials.field-error', ['id' => 'y-words'])</div>
                </div>
                <div class="cluster form-actions">
                    <button type="submit" class="button primary" name="action" value="add">Add the line</button>
                    <button type="submit" class="button secondary" name="action" value="another">Add it, then type another</button>
                    <a class="button secondary" href="{{ route('bank') }}">Cancel</a>
                </div>
                <p class="help">It posts nothing: the line is then to match, like one from a file. If a file later brings in the same line, it is shown as looking alike.</p>
            </form>
        @endif
    </div>
@endsection
