@extends('anvil-ui::layouts.app')

{{--
    "Take this match off" (MatchesController@takeOffForm and @takeOff; mockups/books-0.9, match-take-off).
      match, account, bank, books, names, rule  as MatchesController gives them
      reason    as typed
      stays     whether something stands in the way
      problems  App\Http\Books\Problems
--}}

@use('Anvil\Core\Clock')
@use('App\Banking\BankMatches')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')

@php
    $on = Clock::local($match->matched_at)->format('Y-m-d');
    $named = implode(' and ', array_column($books, 'name'));
    [$is, $it] = count($books) === 1 ? ['stays', 'it'] : ['stay', 'them'];
    $asks = $match->made !== 'matched';
@endphp

@section('title', 'Take this match off')
@section('eyebrow', 'Bank, '.BankPages::account($account))
@section('heading', 'Take this match off')

@section('content')
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => $stays ? 'This match cannot be taken off now.' : 'The match wasn\'t taken off.'])
        <form method="post" action="{{ route('bank.matches.take-off.store', $match) }}" class="panel" novalidate aria-label="Take this match off">
            @csrf
            @include('bank.match.sides')
            <p class="m-why">{{ $match->made === 'recorded' ? 'Recorded from the line' : BankPages::how($match) }}{{ isset($names[$match->matched_by]) ? " by {$names[$match->matched_by]}" : '' }}, <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>.{{ $rule === null ? '' : " {$rule} suggested it." }}</p>
            @if ($stays)
                <div class="cluster form-actions"><a class="button secondary" href="{{ route('bank.account.matched', $account) }}">Back to the matches</a></div>
            @else
                <ul class="defs">
                    @if ($bank !== [])<li>The bank's {{ count($bank) === 1 ? 'line goes' : 'lines go' }} back to To match.</li>@endif
                    @if ($books !== [])<li>{{ $named }} {{ $is }} in the books, unmatched{{ match ($match->made) { 'recorded' => ": void {$it} if {$it} should not be there.", 'returned' => ': a payment the bank returned stays void.', default => '.' } }}</li>@endif
                    @if ($rule !== null)<li>{{ $rule }} is not offered for this line again.</li>@endif
                    <li><strong>The match and its removal are both kept in the history. Nothing is posted.</strong></li>
                </ul>
                @if ($asks)
                    <div class="form-grid after-text">
                        <div class="field span-all"><label for="u-reason">Reason</label><textarea id="u-reason" name="reason" rows="2" maxlength="{{ BankMatches::REASON_LIMIT }}" {!! $problems->attributesWithHelp('u-reason') !!}>{{ $reason }}</textarea><p class="help" id="u-reason-help">Needed here because the match was made together with what it recorded. Other matches are taken off without one.</p>@include('books.partials.field-error', ['id' => 'u-reason'])</div>
                    </div>
                @endif
                <div class="cluster form-actions"><button type="submit" class="button primary">Take the match off</button><a class="button secondary" href="{{ route('bank.matches.show', $match) }}">Leave it</a></div>
            @endif
        </form>
    </div>
@endsection
