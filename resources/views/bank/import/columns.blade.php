@extends('anvil-ui::layouts.app')

{{--
    Which column of a CSV file is which (mockups/books-0.9, import-columns): every guess, or every answer kept
    for the account, in a list that can be changed, over the first five lines read that way.
      csv         Anvil\Platform\Statements\Csv\CsvReading: the columns, and the file's first rows
      chosen      App\Http\Banking\ImportForm::shownColumns()
      lines       the first five lines as read, or none while they can't be
      signsKnown  whether an amount's sign says which way the money went (a card's may be the other way round)
      account, file, form, problems  as every step's (ImportFileController)
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\ImportForm')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $name = BankPages::account($account);
    $columns = [];

    foreach ($csv->columns->headings as $index => $heading) {
        $columns[$index + 1] = $csv->columns->hasHeadings ? 'Column '.($index + 1).', '.BankPages::shown($heading) : 'Column '.($index + 1);
    }

    $card = BankPages::isCard($account);
    $lists = [
        ['date', 'Date', null],
        ['format', 'Dates are written', ImportForm::FORMATS],
        ['description', 'Description', null],
        ['how', 'Amounts are in', [ImportForm::ONE => 'One column', ImportForm::TWO => 'Two columns, out and in']],
        ['amount', 'Amount, if one column', null],
        ['out', $card ? 'Charges, if two columns' : 'Money out, if two columns', null],
        ['in', $card ? 'Paid or refunded, if two columns' : 'Money in, if two columns', null],
        ['mark', 'Before the cents', ['.' => 'A point, as in 12.50', ',' => 'A comma, as in 12,50']],
        ['check', 'Check number', null],
        ['balance', 'Balance', null],
        ['memo', 'More words', null],
    ];
    $must = ['date', 'description'];
@endphp

@section('title', 'Which column is which')
@section('eyebrow', 'Import a file')
@section('heading', 'Which column is which?')

@section('content')
    <p class="page-lead">{{ $csv->answered && $form->columns === null ? 'Read as you answered for this account before.' : 'Read from the headings and the values.' }} Check it against the lines below, and change what is wrong.</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'The lines can\'t be read that way.'])
        @include('bank.import.facts')
        <form method="post" action="{{ route('bank.import.answer', $file->id) }}" class="panel" novalidate aria-label="Which column is which">
            @csrf
            {{-- Enter in a list reads again: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="again" hidden tabindex="-1">Read again with these answers</button>
            @include('bank.import.hidden', ['without' => ['col', 'checked']])
            <div class="form-grid">
                @foreach ($lists as [$field, $label, $options])
                    <div class="field"><label for="c-{{ $field }}">{{ $label }}</label><select id="c-{{ $field }}" name="col[{{ $field }}]" {!! $problems->attributes("c-{$field}") !!}>
                        @if ($options === null)
                            <option value="">{{ in_array($field, $must, true) ? 'Choose a column' : 'Not in this file' }}</option>
                        @elseif (! isset($options[$chosen[$field]]))
                            <option value="">Choose</option>
                        @endif
                        @foreach ($options ?? $columns as $value => $words)
                            <option value="{{ $value }}" @selected((string) $value === $chosen[$field])>{{ $words }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => "c-{$field}"])</div>
                @endforeach
            </div>
            @if ($csv->dateProof !== null && $form->columns === null)
                <p class="help facts-note">{{ $csv->dateProof }} in the file can be read only one way, so the order of the dates is certain.</p>
            @endif
            @if ($lines !== [])
                <h2 class="field-label">{{ count($lines) === 1 ? 'The line' : 'The first '.([2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five'][count($lines)]).' lines' }}, read that way</h2>
                <table class="amount-table rtable money-lines">
                    <caption class="visually-hidden">The first lines of {{ $file->name }} as read</caption>
                    <thead><tr><th scope="col">Description</th><th scope="col">Date</th><th scope="col">Check</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Balance</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr>
                                <td class="lead">{{ BankPages::shown($line->description, $line->memo) }}</td>
                                <td class="full" data-label="Date"><time datetime="{{ $line->date }}">{{ Figures::words($line->date) }}</time></td>
                                <td class="full" data-label="Check">{{ $line->checkNumber }}</td>
                                <td class="num main-amount" data-label="Amount">{{ Settling::plain($line->amountMinor) }}@if ($signsKnown && $line->amountMinor !== 0)<span class="m-dir">{{ BankPages::direction($account, $line->amountMinor) }}</span>@endif</td>
                                <td class="num" data-label="Balance">{{ $line->balanceMinor === null ? '' : Settling::plain($line->balanceMinor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="columns">These are right</button>
                <button type="submit" class="button secondary" name="action" value="again">Read again with these answers</button>
                <button type="submit" class="button secondary" name="action" value="cancel">Cancel</button>
            </div>
            <p class="help">Your answers are remembered for {{ $name }} once lines come in, and filled in next time.</p>
        </form>
        @include('bank.import.sample')
    </div>
@endsection
