@extends('anvil-ui::layouts.app')

{{--
    "Record these 4 expenses?" (RuledLinesController; mockups/books-0.9, rule-record).
      account   App\Models\LedgerAccount
      rows      line, kind, place (the rule's), contact and account (ids), memo, form (what is sent for it, in one field)
      count     how many there are in all; fewer, how many of those the list offered are not here now
      what      "expenses", or "lines" when they are of several kinds
      chart, contacts  by id (contacts: names)
      openBills  notices that a line may have paid a bill (App\Http\Bills\OpenBillWords), none twice
      total     what the bank's lines come to; posts, what is posted (invoicing.partials.posts)
      problems  App\Http\Books\Problems
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\RecordWords')
@use('App\Http\Banking\ToMatch')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $many = count($rows);
    $one = $many === 1;
    $mixed = str_starts_with($what, 'line');
    $title = 'Record '.($one ? 'this' : 'these '.number_format($many))." {$what}?";
    $name = BankPages::account($account);
@endphp

@section('title', $title)
@section('eyebrow', "Bank, {$name}")
@section('heading', $title)

@section('content')
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'Nothing was recorded.'])
        @if ($fewer > 0)
            <div class="notice info" role="status"><strong>{{ ucfirst(ToMatch::number($fewer)) }} of those the list offered {{ $fewer === 1 ? 'is' : 'are' }} not here.</strong> {{ $fewer === 1 ? 'It is' : 'They are' }} matched since, or something recorded since agrees with {{ $fewer === 1 ? 'it' : 'them' }}. <a href="{{ route('bank.account', $account) }}">See the lines to match</a></div>
        @endif
        @foreach ($openBills as $open)
            @include('expenses.bills.partials.open-bills-notice', ['open' => $open])
        @endforeach
        <form method="post" action="{{ route('bank.record-each.store', $account) }}" class="panel" aria-label="{{ rtrim($title, '?') }}">
            @csrf
            <ul class="defs">
                <li>{{ $one ? 'The line below' : 'Each line below' }} becomes {{ $mixed ? 'what its rule suggests' : 'one '.rtrim($what, 's') }}, dated the bank's date and matched to its line in the same step. A line dated in closed books is dated the first open day.</li>
                <li>Untick any that is something else: it stays to match.</li>
                @if ($count > $many)<li>There are {{ number_format($count) }} in all. The rest are offered once these are done.</li>@endif
                <li><strong>Each is recorded once and never edited. A mistake is corrected by taking the match off, then voiding it.</strong></li>
            </ul>
            <table class="amount-table rtable money-lines tick-table">
                <caption class="visually-hidden">What the rules suggest</caption>
                <thead><tr><th scope="col" class="c-tick">Record</th><th scope="col">The bank's line</th><th scope="col">{{ $mixed ? 'As' : 'Vendor' }}</th><th scope="col">Account and memo</th><th scope="col">Rule</th><th scope="col" class="num">Amount</th></tr></thead>
                <tbody>
                    @foreach ($rows as $index => $row)
                        @php
                            $line = $row['line'];
                            $date = Dates::plain($line->line_date);
                            $words = BankPages::words($line);
                            $vendor = $contacts[$row['contact']] ?? 'No vendor';
                        @endphp
                        <tr><td class="c-tick"><input type="hidden" name="row[{{ $index }}][form]" value="{{ $row['form'] }}"><label class="choice"><input type="checkbox" id="c-on-{{ $index }}" name="row[{{ $index }}][on]" value="1" @checked(! $problems->any())><span>Record<span class="visually-hidden">: {{ $words }}, line {{ $loop->iteration }}, {{ Settling::plain($line->amount_minor) }}</span></span></label></td><td class="lead">{{ $words }}<span class="m-sub"><time datetime="{{ $date }}">{{ Figures::short($date) }}</time></span></td><td class="full" data-label="{{ $mixed ? 'As' : 'Vendor' }}">@if ($mixed){{ RecordWords::name($row['kind']) }}@if ($row['kind']->value !== 'transfer')<span class="m-sub">{{ $vendor }}</span>@endif @else{{ $row['kind']->value === 'transfer' ? 'None: a transfer' : $vendor }}@endif</td><td class="full" data-label="Account and memo">{{ BankPages::account($chart[$row['account']]) }}<span class="m-sub">{{ $row['memo'] }}</span></td><td data-label="Rule">{{ $row['place'] }}</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($line->amount_minor) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="total-row"><td class="hide-phone"></td><td class="full" colspan="4">Together, on {{ $name }}</td><td class="num main-amount" data-label="Together, on {{ $name }}">{{ Settling::plain($total) }}</td></tr></tfoot>
            </table>
            <div class="cluster form-actions"><button type="submit" class="button primary">Record the ticked {{ $one || $mixed ? 'lines' : $what }}</button><a class="button secondary" href="{{ route('bank.account', $account) }}">Back, nothing recorded</a></div>
        </form>
        <section class="panel" aria-labelledby="cf-posts">
            <div class="panel-heading"><div><p class="eyebrow">What it posts</p><h2 id="cf-posts">{{ $one ? 'One entry' : ucfirst(ToMatch::number($many)).' entries, their lines together' }}</h2></div></div>
            @include('invoicing.partials.posts', ['rows' => $posts, 'caption' => 'The lines it posts'])
            @if (! $one)<p class="sign-rule">Each is an entry of its own. This is all of them, ticked or not.</p>@endif
        </section>
    </div>
@endsection
