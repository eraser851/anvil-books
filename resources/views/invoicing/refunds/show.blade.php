@extends('anvil-ui::layouts.app')

{{--
    A refund (CreditController@refund). Not drawn in the mockups (NOTES.md section 5): it follows
    the payment's page (payment, payment-voided): its facts, the credits it drew from, its void.
      refund        App\Models\CustomerRefund
      contact       App\Models\Contact, or null; account: the bank account it was paid from
      entry         its entry (id, number), or null; reversal: its void's entry, or null
      void          App\Models\DocumentVoid, or null
      drawn         name, url, amount_minor: the credits it drew from
      voidRefusals  why it can't be voided on the date (empty when it can)
      on            the date the void is asked on
      news          what was just recorded (invoicing.partials.news), or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = 'Refund '.$refund->id;
    $date = Dates::plain((string) $refund->refund_date);
    $customer = $contact?->name ?? '';
    $sentence = static fn (string $text): string => preg_match('/[.!?]$/', rtrim($text)) === 1 ? rtrim($text) : rtrim($text).'.';
@endphp

@section('title', $name)
@section('eyebrow', 'Refund to '.$customer)
@section('heading', $name)
@section('actions')
    <div class="chips">
        @if ($void !== null)
            <span class="chip off">Void</span>
            @if ($reversal !== null)<span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $reversal->id) }}">{{ $reversal->number }}</a></span>@endif
        @else
            <span class="chip ok">Recorded</span>
            @include('bank.partials.chip')
        @endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('invoicing.partials.news')
        @if ($void !== null)
            @php($voidDate = Dates::plain((string) $void->void_date))
            <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $voidDate }}">{{ Figures::words($voidDate) }}</time>@if ($reversal !== null) by <a class="entry-no" href="{{ route('journal.entry', $reversal->id) }}">{{ $reversal->number }}</a>@endif:</strong> {{ $sentence($void->reason) }} The credit it paid back is {{ $customer }}'s again from that date.</div>
        @endif

        <section class="panel" aria-labelledby="facts-r{{ $refund->id }}">
            <h2 id="facts-r{{ $refund->id }}" class="visually-hidden">About refund {{ $refund->id }}</h2>
            <dl class="entry-facts">
                <div><dt>Customer</dt><dd>@if ($contact !== null)<a href="{{ route('sales.customer', $contact) }}">{{ $customer }}</a>@endif</dd></div>
                <div><dt>Date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>Amount</dt><dd>{{ Settling::words($refund->amount_minor) }}</dd></div>
                <div><dt>Method</dt><dd>{{ Settling::method($refund->method, $refund->reference) }}</dd></div>
                @if ($account !== null)<div><dt>Paid from</dt><dd>{{ $account->code }} {{ $account->name }}</dd></div>@endif
                @if ($entry !== null)<div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry->id) }}">{{ $entry->number }}</a></dd></div>@endif
                @include('bank.partials.at-the-bank')
                @if ($refund->memo !== null && $refund->memo !== '')<div><dt>Memo</dt><dd>{{ $refund->memo }}</dd></div>@endif
            </dl>
            <table class="amount-table rtable">
                <caption class="visually-hidden">The credit refund {{ $refund->id }} paid back</caption>
                <thead><tr><th scope="col">Drawn from</th><th scope="col" class="num">Amount</th></tr></thead>
                <tbody>
                    @foreach ($drawn as $row)
                        <tr><td class="lead"><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></td><td class="num" data-label="Amount">{{ Settling::plain($row['amount_minor']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        @can('manage-sales')
            @if ($void === null)
                <section class="panel" aria-labelledby="rv-{{ $refund->id }}">
                    <div class="panel-heading"><div><p class="eyebrow">Correcting it</p><h2 id="rv-{{ $refund->id }}">Void this refund</h2></div></div>
                    @if ($voidRefusals === [])
                        <div class="cluster"><a class="button secondary" href="{{ route('sales.refund.void', $refund) }}">Void refund {{ $refund->id }}</a></div>
                    @endif
                    <p class="disabled-note">A refund recorded by mistake is voided: the void turns its entry around, and the credit it paid back is the customer's again.</p>
                    @if ($voidRefusals !== [])
                        <p class="disabled-note">Void is not available: @include('bank.partials.refusals', ['refusals' => $voidRefusals, 'entryId' => $refund->entry_id])</p>
                    @endif
                </section>
            @endif
        @endcan
    </div>
@endsection
