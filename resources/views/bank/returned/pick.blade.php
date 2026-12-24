@extends('anvil-ui::layouts.app')

{{--
    "The bank returned this payment": which payment (ReturnsController@pick and @store; mockups/books-0.9, returned-pick).
      line      App\Models\BankLine of money out; account, its App\Models\LedgerAccount; attempt, the line's
      payments  payment, customer, words: those of the same amount that stand, the latest first; more, whether some are not listed
      chosen    the id chosen, or null
      problems  App\Http\Books\Problems
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Sales\Settling')

@section('title', 'The bank returned this payment')
@section('eyebrow', 'Bank, '.BankPages::account($account))
@section('heading', 'The bank returned this payment')

@section('content')
    <p class="page-lead">A customer's check or payment that did not hold. Choose which one the bank took back.</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'The return wasn\'t recorded.'])
        <form method="post" action="{{ route('bank.returned.store', $line) }}" class="panel" novalidate aria-label="Which payment came back">
            @csrf
            <input type="hidden" name="attempt" value="{{ $attempt }}">
            <div class="line-fixed">@include('bank.partials.side', ['label' => 'The bank\'s line', 'lines' => BankPages::side([$line])])</div>
            @if ($payments === [])
                <p><strong>No payment of {{ Settling::plain(-$line->amount_minor) }} stands.</strong> Only a payment of exactly this amount can be the one the bank took back. If the bank took a fee in the same line, record the line as what it is, and void the payment.</p>
                <div class="cluster form-actions"><a class="button secondary" href="{{ route('bank.account', $account) }}">Back</a></div>
            @else
                <fieldset>
                    <legend>Payments of {{ Settling::plain(-$line->amount_minor) }} that stand</legend>
                    <div class="choice-stack">
                        @foreach ($payments as $row)
                            <label class="choice"><input type="radio" id="rp-{{ $loop->index }}" name="payment" value="{{ $row['payment']->id }}" @checked($chosen === $row['payment']->id) @if ($problems->field('rp-0') !== null) aria-invalid="true" aria-describedby="rp-0-error" @endif><span>Payment {{ $row['payment']->id }}, {{ $row['customer'] }}<span class="help">{{ $row['words'] }}</span></span></label>
                        @endforeach
                    </div>
                    @include('books.partials.field-error', ['id' => 'rp-0'])
                </fieldset>
                @if ($more)<p class="help facts-note">These are the latest {{ count($payments) }} of that amount.</p>@endif
                <p class="help facts-note">Only payments of exactly this amount are listed. If the bank took a fee in the same line, it is not one of these.</p>
                <div class="cluster form-actions"><button type="submit" class="button primary">Continue</button><a class="button secondary" href="{{ route('bank.account', $account) }}">Cancel</a></div>
                <p class="help">Next, one question says what will be recorded, before anything is.</p>
            @endif
        </form>
    </div>
@endsection
