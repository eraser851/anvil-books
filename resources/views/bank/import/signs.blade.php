@extends('anvil-ui::layouts.app')

{{--
    How purchases are written, when the file's signs are in doubt (mockups/books-0.9, import-signs). Neither is chosen.
      lines  the file's first lines, no sign turned
      read   App\Banking\ReadStatement
      account, file, form, problems  as every step's (ImportFileController)
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $card = BankPages::isCard($account);
    $example = current(array_filter($lines, static fn ($line): bool => $line->amountMinor !== 0 && ($line->type === 'DEBIT' || $line->type === null))) ?: $lines[0];
    $words = BankPages::shown($example->description, $example->memo);
    $written = Settling::plain($example->amountMinor);
    [$size, $above] = [Settling::plain(abs($example->amountMinor)), $example->amountMinor > 0];
    $out = $card ? 'a charge' : 'money out';
    $in = $card ? 'a payment or a refund' : 'money in';
@endphp

@section('title', 'How are purchases written')
@section('eyebrow', 'Import a file')
@section('heading', 'How are purchases written?')

@section('content')
    <p class="page-lead">{{ $read->format === 'csv' ? 'Card companies differ, and a CSV file does not say.' : 'Card companies differ. This file\'s signs are the other way round from what its format says.' }}</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'The amounts weren\'t read yet.'])
        @include('bank.import.facts')
        <form method="post" action="{{ route('bank.import.answer', $file->id) }}" class="panel" novalidate aria-label="How are purchases written">
            @csrf
            @include('bank.import.hidden', ['without' => ['signs']])
            <p>{{ $read->format === 'csv' ? 'Look for a purchase you know in the lines below.' : 'Every line the file calls a debit is above zero. Read as written, each would '.($card ? 'lower what is owed.' : 'be money in.') }}</p>
            <fieldset class="facts-note" {!! $problems->attributes('g-signs') !!}><legend>In this file, {{ $card ? 'a purchase' : 'money out' }} is written</legend>
                <div class="choice-stack">
                    <label class="choice"><input type="radio" name="signs" value="plus" id="g-plus"><span>{{ $size }}, above zero<span class="help">{{ $words }}, {{ $written }} in the file, is then {{ $above ? $out : $in }} of {{ $size }}. Every sign is turned as it is read.</span></span></label>
                    <label class="choice"><input type="radio" name="signs" value="minus"><span>{{ Settling::plain(-abs($example->amountMinor)) }}, below zero<span class="help">{{ $words }}, {{ $written }} in the file, is then {{ $above ? $in : $out }} of {{ $size }}. Signs are read as written.</span></span></label>
                </div>
                @include('books.partials.field-error', ['id' => 'g-signs'])
            </fieldset>
            <h2 class="field-label">The file's first lines</h2>
            <table class="amount-table rtable money-lines">
                <caption class="visually-hidden">The first lines of {{ $file->name }}, as written</caption>
                <thead><tr><th scope="col">Description</th><th scope="col">Date</th><th scope="col" class="num">In the file</th></tr></thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr><td class="lead">{{ BankPages::shown($line->description, $line->memo) }}</td><td data-label="Date"><time datetime="{{ $line->date }}">{{ Figures::short($line->date) }}</time></td><td class="num main-amount" data-label="In the file">{{ Settling::plain($line->amountMinor) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <div class="cluster form-actions"><button type="submit" class="button primary" name="action" value="purchases">Read the signs that way</button><button type="submit" class="button secondary" name="action" value="cancel">Cancel</button></div>
            <p class="help">{{ $read->format === 'csv' ? 'The answer is remembered for '.BankPages::account($account).' once lines come in.' : 'Neither is chosen for you. It is asked for each such file.' }}</p>
        </form>
    </div>
@endsection
