@extends('anvil-ui::layouts.app')

{{--
    A file with several accounts: which one is for this account (mockups/books-0.9, import-account's second card).
      accounts  App\Banking\ReadStatement::$accounts
      account, file, form, problems  as every step's (ImportFileController)
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')

@php
    $name = BankPages::account($account);
    $offered = array_values(array_filter($accounts, static fn (array $one): bool => $one['fits']));
    $others = count($accounts) - count($offered);
@endphp

@section('title', 'Which account in the file')
@section('eyebrow', 'Import a file')
@section('heading', 'Which account in the file?')

@section('content')
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'Nothing was read yet.'])
        @include('bank.import.facts')
        <form method="post" action="{{ route('bank.import.answer', $file->id) }}" class="panel" novalidate aria-label="Which account in the file">
            @csrf
            @include('bank.import.hidden', ['without' => ['which']])
            <fieldset {!! $problems->attributes('w-account') !!}><legend>This file holds {{ count($accounts) }} accounts: which one is for {{ $name }}?</legend>
                <div class="choice-stack">
                    @foreach ($offered as $one)
                        <label class="choice"><input type="radio" name="which" value="{{ $one['number'] }}" @if ($loop->first) id="w-first" @endif><span>{{ $one['type'] === null ? ($one['kind'] === 'card' ? 'Card' : 'Account') : ucfirst(strtolower($one['type'])) }}{{ $one['last_four'] === null ? '' : ", ending {$one['last_four']}" }}<span class="help">{{ Figures::count($one['lines'], 'line', 'lines') }}@if ($one['first_date'] !== null), {{ Figures::words($one['first_date']) }}@if ($one['last_date'] !== $one['first_date']) to {{ Figures::words($one['last_date']) }}@endif @endif</span></span></label>
                    @endforeach
                </div>
                @include('books.partials.field-error', ['id' => 'w-account'])
            </fieldset>
            <div class="cluster form-actions"><button type="submit" class="button primary" name="action" value="account">Use this one</button><button type="submit" class="button secondary" name="action" value="cancel">Cancel</button></div>
            <p class="help">{{ count($offered) > 1 ? 'Any other needs an import of its own.' : 'It is the only one of its kind in the file.' }}@if ($others > 0) {{ $others === 1 ? 'Another account in it is of another kind and is not offered here.' : "{$others} accounts in it are of another kind and are not offered here." }}@endif</p>
        </form>
    </div>
@endsection
