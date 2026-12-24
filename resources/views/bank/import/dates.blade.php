@extends('anvil-ui::layouts.app')

{{--
    How a CSV file's dates are written, when every one of them reads two ways (mockups/books-0.9, import-dates).
    Neither is chosen for the person.
      written  the first line's date, as it is
      orders   list of value, words, date (that date read so), span ([first, last] or null)
      csv      Anvil\Platform\Statements\Csv\CsvReading
      account, file, form, problems  as every step's (ImportFileController)
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')

@php
    $between = [',' => 'commas', ';' => 'semicolons', "\t" => 'tabs', '|' => 'bars'][$csv->delimiter] ?? 'commas';
@endphp

@section('title', 'How are the dates written')
@section('eyebrow', 'Import a file')
@section('heading', 'How are the dates written?')

@section('content')
    <p class="page-lead">Every date in this file can be read two ways, so it is asked and not guessed.</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'The dates weren\'t read yet.'])
        @include('bank.import.facts')
        <form method="post" action="{{ route('bank.import.answer', $file->id) }}" class="panel" novalidate aria-label="How are the dates written">
            @csrf
            @include('bank.import.hidden')
            <fieldset {!! $problems->attributes('d-order') !!}><legend>The first line's date is written <span class="as-written">{{ $written }}</span>, which is</legend>
                <div class="choice-stack">
                    @foreach ($orders as $order)
                        <label class="choice"><input type="radio" name="order" value="{{ $order['value'] }}" @if ($loop->first) id="d-first" @endif><span><time datetime="{{ $order['date'] }}">{{ Figures::words((string) $order['date']) }}</time><span class="help">{{ $order['words'] }}.@if ($order['span'] !== null) The file then runs from {{ Figures::words($order['span'][0]) }} to {{ Figures::words($order['span'][1]) }}.@endif</span></span></label>
                    @endforeach
                </div>
                @include('books.partials.field-error', ['id' => 'd-order'])
            </fieldset>
            <div class="cluster form-actions"><button type="submit" class="button primary" name="action" value="dates">Read the dates that way</button><button type="submit" class="button secondary" name="action" value="cancel">Cancel</button></div>
            <p class="help">Neither is chosen for you. The answer is remembered for {{ BankPages::account($account) }} once lines come in.</p>
        </form>
        @include('bank.import.sample', ['note' => 'Parts of a line are separated by '.$between.($csv->columns->decimalMark === ',' ? ' and cents by a comma: both are read.' : '.')])
    </div>
@endsection
