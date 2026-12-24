@extends('anvil-ui::layouts.app')

{{--
    A match's own page (MatchesController@show): both sides, how it came to be, and whether it was taken off.
      match, account, bank, books, names, rule  as MatchesController gives them
      stays                                     why it can't be taken off (App\Ledger\Refusal), none when it can
--}}

@use('Anvil\Core\Clock')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')

@php
    $on = Clock::local($match->matched_at)->format('Y-m-d');
    $off = $match->removal === null ? null : Clock::local($match->removal->removed_at)->format('Y-m-d');
    $by = static fn (?int $id): string => isset($names[$id]) ? " by {$names[$id]}" : '';
@endphp

@section('title', "Match {$match->id}")
@section('eyebrow', 'Bank, '.BankPages::account($account))
@section('heading', "Match {$match->id}")
@section('actions')
    <div class="chips"><span class="chip {{ $off === null ? 'ok' : 'off' }}">{{ $off === null ? 'Matched' : 'Taken off' }}</span></div>
@endsection

@section('content')
    <div class="stack-lg bank">
        @include('bank.partials.news')
        <section class="panel" aria-labelledby="ms-h">
            <h2 id="ms-h" class="visually-hidden">Both sides</h2>
            @include('bank.match.sides')
            <dl class="entry-facts facts-note">
                <div><dt>How</dt><dd>{{ $match->made === 'recorded' ? 'Recorded from the line' : BankPages::how($match) }}{{ $rule === null ? '' : ", as a rule suggested ({$rule})" }}</dd></div>
                <div><dt>Matched</dt><dd><time datetime="{{ $on }}">{{ Figures::words($on) }}</time>{{ $by($match->matched_by) }}</dd></div>
                @if ($match->reason !== null)<div><dt>Why they go together</dt><dd>{{ $match->reason }}</dd></div>@endif
                @if ($off !== null)<div><dt>Taken off</dt><dd><time datetime="{{ $off }}">{{ Figures::words($off) }}</time>{{ $by($match->removal->removed_by) }}{{ $match->removal->reason === null ? '' : ": {$match->removal->reason}" }}</dd></div>@endif
            </dl>
            @foreach ($stays as $refusal)<p class="disabled-note">It can't be taken off now. {{ $refusal->sentence }}</p>@endforeach
            <div class="cluster form-actions">
                @can('reconcile-bank')@if ($off === null && $stays === [])<a class="button secondary" href="{{ route('bank.matches.take-off', $match) }}">Take the match off</a>@endif @endcan
                <a class="button secondary" href="{{ route('bank.account.matched', $account) }}">All matches of {{ BankPages::account($account) }}</a>
            </div>
        </section>
    </div>
@endsection
