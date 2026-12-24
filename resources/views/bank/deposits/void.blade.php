@extends('anvil-ui::layouts.app')

{{--
    "Void Deposit 1?" (DepositsController@voidForm and @void; mockups/books-0.9, deposit-void): what it does, what it
    posts, its date and its reason, answered here; or why it can't be done now.
      deposit, account  what it is about
      payments          the ids of the payments it holds
      date, reason      as typed
      key               the form's request key
      stays             what stands in the way whatever the date (empty when nothing does)
      posts             the lines the reversal posts
      problems, closedThrough
--}}

@use('App\Banking\Deposits')
@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\DepositForm')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = $deposit->label();
    $dated = Dates::plain((string) $deposit->deposit_date);
@endphp

@section('title', "Void {$name}?")
@section('eyebrow', $name)
@section('heading', "Void {$name}?")

@section('content')
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => "{$name} wasn't voided."])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'A void is dated after it.'])
        <form method="post" action="{{ route('bank.deposits.void.store', $deposit) }}" class="panel" novalidate aria-label="Void {{ $name }}">
            @csrf
            <input type="hidden" name="key" value="{{ $key }}">
            <dl class="entry-facts">
                <div><dt>Date</dt><dd><time datetime="{{ $dated }}">{{ Figures::words($dated) }}</time></dd></div>
                <div><dt>Into</dt><dd>{{ BankPages::account($account) }}</dd></div>
                <div><dt>Amount</dt><dd>{{ Settling::words($deposit->amount_minor) }}</dd></div>
            </dl>
            @if ($stays !== [])
                @if (! $problems->any())<p><strong>It can't be voided now:</strong> @include('bank.partials.refusals', ['refusals' => $stays, 'entryId' => $deposit->entry_id])</p>@endif
                <div class="cluster form-actions"><a class="button secondary" href="{{ route('bank.deposits.show', $deposit) }}">Back to {{ $name }}</a></div>
            @else
                <ul class="defs">
                    @if ($payments === [])
                        <li>It holds no payments, so nothing goes back to undeposited funds.</li>
                    @elseif (count($payments) === 1)
                        <li>{{ DepositForm::named($payments) }} goes back to Undeposited funds and can be paid in again. The payment itself, and what it paid, does not change.</li>
                    @else
                        <li>{{ DepositForm::named($payments) }} go back to Undeposited funds and can be paid in again. The payments themselves, and what they paid, do not change.</li>
                    @endif
                    <li>{{ $name }} keeps its number and its page, marked void.</li>
                    <li><strong>A void is final.</strong></li>
                </ul>
                <div class="form-grid after-text">
                    <div class="field"><label for="v-date">The void is dated</label><input type="date" id="v-date" name="date" value="{{ $date }}" {!! $problems->attributesWithHelp('v-date') !!}><p class="help" id="v-date-help">On or after the deposit's date, and after the books' closed date.</p>@include('books.partials.field-error', ['id' => 'v-date'])</div>
                    <div class="field span-all"><label for="v-reason">Reason</label><textarea id="v-reason" name="reason" rows="2" maxlength="{{ Deposits::REASON_LIMIT }}" {!! $problems->attributes('v-reason') !!}>{{ $reason }}</textarea>@include('books.partials.field-error', ['id' => 'v-reason'])</div>
                </div>
                <div class="cluster form-actions"><button type="submit" class="button primary">Void {{ $name }}</button><a class="button secondary" href="{{ route('bank.deposits.show', $deposit) }}">Leave it</a></div>
            @endif
        </form>
        @if ($stays === [])
            <section class="panel" aria-labelledby="cf-posts">
                <div class="panel-heading"><div><p class="eyebrow">What it posts</p><h2 id="cf-posts">The entry, line by line</h2></div></div>
                @include('invoicing.partials.posts', ['rows' => $posts, 'caption' => 'The lines it posts'])
            </section>
        @endif
    </div>
@endsection
