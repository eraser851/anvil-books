@extends('anvil-ui::layouts.app')

{{--
    "Is this the account ending 4410?", asked once for an account's first OFX or QFX file (mockups/books-0.9, import-account).
      read  App\Banking\ReadStatement: the account the file names, and the one kept before if it was another
      account, file, form, problems  as every step's (ImportFileController)
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')

@php
    $name = BankPages::account($account);
    $four = $read->fileAccount?->lastFour;
    $question = $four === null ? "Is this file for {$name}?" : "Is this the account ending {$four}?";
    $one = $read->accounts[($form->which ?? 1) - 1] ?? $read->accounts[0];
@endphp

@section('title', rtrim($question, '?'))
@section('eyebrow', 'Import a file')
@section('heading', $question)

@section('content')
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'Nothing was read yet.'])
        @include('bank.import.facts')
        <form method="post" action="{{ route('bank.import.answer', $file->id) }}" class="panel" aria-label="{{ rtrim($question, '?') }}">
            @csrf
            @include('bank.import.hidden')
            <ul class="defs">
                <li>The file names {{ $four === null ? 'an account' : "an account ending {$four}" }}, and holds {{ Figures::count($one['lines'], 'line', 'lines') }}@if ($one['first_date'] !== null) from {{ Figures::words($one['first_date']) }} to {{ Figures::words($one['last_date']) }}@endif.</li>
                @if ($read->keptLastFour !== null)
                    <li>Files for {{ $name }} named an account ending {{ $read->keptLastFour }} until now. Say yes if the {{ BankPages::isCard($account) ? 'card' : 'account' }} was replaced: this number then takes the other's place.</li>
                @else
                    <li>It is the first OFX or QFX file for {{ $name }}, so it is asked once. Such a file for {{ $name }} is then recognized, and refused on any other account.</li>
                @endif
                <li><strong>The account number is not kept: only its last four digits, and a fingerprint that recognizes it.</strong></li>
            </ul>
            <div class="cluster form-actions"><button type="submit" class="button primary" name="action" value="confirm">Yes, this is {{ $name }}</button><button type="submit" class="button secondary" name="action" value="cancel">No, choose again</button></div>
            <p class="help">A yes is kept at once, whether or not a line comes in. It can be taken back from the account's bank start.</p>
        </form>
    </div>
@endsection
