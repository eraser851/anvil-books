@extends('anvil-ui::layouts.app')

{{--
    "Confirm these 9 matches?" (MatchesController@question and @confirm; mockups/books-0.9, match-confirm).
      account   App\Models\LedgerAccount
      pairs     App\Http\Banking\ToMatch::together(): each match, both sides
      count     how many there are in all
      problems  App\Http\Books\Problems
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\ToMatch')
@use('App\Http\Books\Figures')

@php
    $many = count($pairs);
    $lines = array_sum(array_map(static fn (array $pair): int => count($pair['bank']), $pairs));
    $title = 'Confirm '.($many === 1 ? 'this match?' : 'these '.number_format($many).' matches?');
@endphp

@section('title', $title)
@section('eyebrow', 'Bank, '.BankPages::account($account))
@section('heading', $title)

@section('content')
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'Nothing was matched.'])
        <form method="post" action="{{ route('bank.confirm.store', $account) }}" class="panel" aria-labelledby="mc-h">
            @csrf
            <h2 id="mc-h">{{ ucfirst(ToMatch::number($many)) }} {{ $many === 1 ? 'match' : 'matches' }}, {{ ToMatch::number($lines) }} {{ $lines === 1 ? 'bank line' : 'bank lines' }}</h2>
            <ul class="defs">
                <li>Each pair below agrees to the cent. Untick any that is not right: it stays to match.</li>
                <li>Matching posts nothing: no balance in the books changes.</li>
                @if ($count > $many)<li>There are {{ number_format($count) }} in all. The rest are offered once these are done.</li>@endif
                <li><strong>Each match is kept with your name and the time. It can be taken off until its statement is reconciled.</strong></li>
            </ul>
            <hr>
            <ul class="match-list two-col">
                @foreach ($pairs as $index => $pair)
                    <li>
                        <label class="choice m-tick"><input type="checkbox" id="c-on-{{ $index }}" name="pair[{{ $index }}][on]" value="1" @checked(! $problems->any())><span>Match {{ $loop->iteration }} of {{ $many }}</span></label>
                        @include('bank.match.hidden', ['fields' => $pair['form']->hidden("pair[{$index}]")])
                        @include('bank.partials.side', ['label' => count($pair['bank']) === 1 ? 'The bank\'s line' : 'The bank\'s lines', 'lines' => BankPages::side($pair['bank']), 'sum' => true])
                        @include('bank.partials.books-side', ['label' => 'In the books', 'items' => $pair['books']])
                    </li>
                @endforeach
            </ul>
            <div class="cluster form-actions"><button type="submit" class="button primary">Confirm the ticked matches</button><a class="button secondary" href="{{ route('bank.account', $account) }}">Back, nothing matched</a></div>
        </form>
    </div>
@endsection
