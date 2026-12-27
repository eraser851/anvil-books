@extends('anvil-ui::layouts.app')

{{--
    Choosing lines to match by hand (MatchesController@create and @store; mockups/books-0.9: match-by-hand, match-cent-off).
      account   App\Models\LedgerAccount
      form      App\Http\Banking\MatchForm: what is chosen
      dates     the first and last day listed
      bank      the bank's lines (rows, more), with attempts by id
      books     what is in the books (rows, more), named by the same places (BankPages::inTheBooks())
      sums      the amounts chosen on each side
      only      the bank's line, when one is chosen: it may be recorded instead; openBills, that it may have paid a bill, or null
      withBills whether bills have a start date
      problems  App\Http\Books\Problems
--}}

@use('Anvil\Core\Money')
@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\MatchForm')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')

@php
    $name = BankPages::account($account);
    $total = static fn (array $amounts): Money => Money::sum(array_map(Money::ofMinor(...), $amounts));
    [$bankSum, $bookSum] = [$total($sums['bank']), $total($sums['books'])];
    $apart = $bankSum->minus($bookSum)->abs();
    [$banks, $inBooks] = [count($sums['bank']), count($sums['books'])];
    $nothing = $banks + $inBooks === 0;
    $equal = ! $nothing && $apart->isZero() && ($banks > 0 ? $inBooks > 0 || $banks > 1 : $inBooks > 1);
@endphp

@section('title', "Choose lines to match, {$name}")
@section('eyebrow', "Bank, {$name}")
@section('heading', 'Choose lines to match')

@section('content')
    <p class="page-lead">Tick the bank's lines, then what they are in the books. Several on either side are one match, when both sides come to the same amount.</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'These weren\'t matched.'])
        <form method="post" action="{{ route('bank.match.store', $account) }}" class="stack-lg" novalidate aria-label="Choose lines to match">
            @csrf
            @include('bank.match.hidden', ['fields' => [['key', $form->key], ['from', $dates[0]], ['to', $dates[1]]]])
            <button type="submit" name="action" value="sums" hidden tabindex="-1">Update the sums</button>
            <div class="pick-cols">
                <section class="panel" aria-labelledby="ph-bank">
                    <div class="panel-heading"><div><h2 id="ph-bank">The bank's lines</h2><p class="muted small"><time datetime="{{ $dates[0] }}">{{ Figures::short($dates[0]) }}</time> to <time datetime="{{ $dates[1] }}">{{ Figures::short($dates[1]) }}</time>, not matched</p></div></div>
                    @if ($bank['rows'] === [])<p>No line of the bank is to match in these days.</p>@endif
                    <ul class="pick-list">
                        @foreach ($bank['rows'] as $line)
                            @php($words = BankPages::words($line))
                            <li><label class="choice"><input type="checkbox" name="bank[]" value="{{ $line->id }}:{{ $attempts[$line->id] ?? 0 }}" @checked(array_key_exists($line->id, $form->bank))><span class="m-what"><strong>{{ $words }}</strong><span class="m-sub"><time datetime="{{ Dates::plain($line->line_date) }}">{{ Figures::short(Dates::plain($line->line_date)) }}</time>@if (BankPages::checkBeside($line->check_number, $words) !== null), check {{ $line->check_number }}@endif</span></span><span class="m-amt num">{{ Settling::plain($line->amount_minor) }}<span class="m-dir">{{ BankPages::direction($account, $line->amount_minor) }}</span></span></label></li>
                        @endforeach
                    </ul>
                    @if ($bank['more'])<p class="help">These are the first of them. The rest come as these are matched.</p>@endif
                </section>
                <section class="panel" aria-labelledby="ph-book">
                    <div class="panel-heading"><div><h2 id="ph-book">In the books</h2><p class="muted small">On {{ $name }}, not matched, in the same days, and any that were outstanding at the bank start</p></div></div>
                    @if ($books['rows'] === [])<p>Nothing in the books is unmatched in these days.</p>@endif
                    <ul class="pick-list">
                        @foreach ($books['rows'] as $index => $item)
                            @php($is = $named[$index])
                            <li><label class="choice"><input type="checkbox" name="books[]" value="{{ MatchForm::token($item) }}" @checked($form->has($item))><span class="m-what"><strong>{{ $is['name'] }}</strong><span class="m-sub">{{ $is['words'] }}, <time datetime="{{ $is['date'] }}">{{ Figures::short($is['date']) }}</time>@if ($item->isStartItem() && $item->line !== null), outstanding at the bank start @endif</span></span><span class="m-amt num">{{ Settling::plain($is['amount']) }}<span class="m-dir">{{ BankPages::direction($account, $is['amount']) }}</span></span></label></li>
                        @endforeach
                    </ul>
                    @if ($books['more'])<p class="help">These are the first of them. The rest come as these are matched.</p>@endif
                    <div class="cluster form-actions"><button type="submit" class="button secondary small" name="action" value="further">Show earlier and later lines</button></div>
                </section>
            </div>
            <section class="sum-dock" aria-label="What is chosen">
                <div @class(['balance-bar', 'ok' => $equal, 'off' => ! $nothing && ! $equal])>
                    <dl><div class="fig"><dt>Bank</dt><dd>{{ Settling::plain($bankSum->minor()) }}</dd></div><div class="fig"><dt>Books</dt><dd>{{ Settling::plain($bookSum->minor()) }}</dd></div><div class="fig"><dt>Difference</dt><dd>{{ $apart->plain() }}</dd></div></dl>
                    <p class="state">@if ($nothing){{ 'Nothing is chosen yet.' }}@else{{ BooksIcons::svg($equal ? 'check' : 'info') }}<span><span class="sum-part">{{ $banks === 0 ? 'None of the bank\'s lines' : Figures::count($banks, 'bank line', 'bank lines') }} and {{ $inBooks === 0 ? 'none' : number_format($inBooks) }} in the books;</span> <span class="sum-part">the sides are {{ $apart->isZero() ? 'equal' : $apart->format().' apart' }}.</span></span>@endif</p>
                </div>
                @if ($banks === 0 && $inBooks > 1)
                    <div class="field"><label for="h-reason">Why these go together</label><input id="h-reason" name="reason" value="{{ $form->reason }}" maxlength="{{ App\Banking\BankMatches::REASON_LIMIT }}" autocomplete="off" {!! $problems->attributesWithHelp('h-reason') !!}><p class="help" id="h-reason-help">Lines in the books alone, such as a mistake and what put it right, are matched to each other when they come to 0.00. The bank never shows them, so say why.</p>@include('books.partials.field-error', ['id' => 'h-reason'])</div>
                @endif
                <div class="cluster form-actions"><button type="submit" class="button primary" name="action" value="match">Match these</button><button type="submit" class="button secondary" name="action" value="sums">Update the sums</button></div>
            </section>
            <div class="cluster"><a class="button secondary" href="{{ route('bank.account', $account) }}">Cancel, nothing matched</a></div>
        </form>
        @if ($only !== null)
            <section class="panel" aria-labelledby="ph-rec"><div class="panel-heading"><div><h2 id="ph-rec">Is it not in the books yet?</h2><p class="muted small">Record what {{ BankPages::words($only) }} is, and it is matched in the same step.</p></div></div>@if ($openBills !== null)@include('expenses.bills.partials.open-bills-notice', ['open' => $openBills])@endif @include('bank.match.record-as', ['line' => $only, 'withBills' => $withBills])</section>
        @endif
        <p class="sign-rule">The sums are worked out by Anvil Books when you choose Update the sums or Match these. Matching posts nothing.</p>
    </div>
@endsection
