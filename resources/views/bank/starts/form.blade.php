@extends('anvil-ui::layouts.app')

{{--
    An account's bank start (BankStartsController; mockups/books-0.9, start-form, start-old-item and
    start-cent-off). Every button sends the form back, so it works without a script.
      form        App\Http\Banking\StartForm
      account     App\Models\LedgerAccount
      card        whether it is a credit card: its balance is typed as what is owed
      books       the books' balance on the date, in cents, or null when the date can't be read
      sums        App\Banking\StartSums once asked for, or null
      lines       what may be ticked as outstanding; earlier: the last day of the months left out, or null
      numberKept  whether an account number of its files is kept from an earlier start
      problems    App\Http\Books\Problems
--}}

@use('Anvil\Ui\Icon')
@use('App\Banking\BankBalance')
@use('App\Banking\MoneyItem')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = BankPages::account($account);
    $known = $books !== null;
    $items = BankPages::inTheBooks(array_values($lines->map(static fn ($line): MoneyItem => MoneyItem::ofLine($line))->all()));
    // A card's sums are what is owed, as its statement prints them.
    $side = static fn (int $minor): int => BankBalance::stored($minor, $card);
@endphp

@section('title', "Start {$name}")
@section('eyebrow', 'Bank')
@section('heading', "Start {$name}")

@section('content')
    <p class="page-lead">The date from which Anvil Books keeps this account's bank lines, and the bank's balance at the end of that day. It posts nothing.</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => "{$name} wasn't started."])
        <form method="post" action="{{ route('bank.starts.store', $account) }}" class="panel" novalidate aria-label="Start {{ $name }}">
            @csrf
            {{-- Enter works the sums out and records nothing: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="sums" hidden tabindex="-1">Update the sums</button>
            <input type="hidden" name="key" value="{{ $form->key }}">
            @if ($form->everyMonth)<input type="hidden" name="months" value="all">@endif
            <div class="doc-head">
                <div class="field"><label for="s-date">Start date</label><input type="date" id="s-date" name="date" value="{{ $form->date }}" {!! $problems->attributesWithHelp('s-date') !!}><p class="help" id="s-date-help">Usually the end of the last statement you agreed. After changing it, update the sums.</p>@include('books.partials.field-error', ['id' => 's-date'])</div>
                <div class="field"><label for="s-bank">{{ $card ? 'What the card was owed on that date' : 'The bank\'s balance on that date' }}</label><input class="amount-in" id="s-bank" name="bank" inputmode="decimal" autocomplete="off" value="{{ $form->bank }}" {!! $problems->attributesWithHelp('s-bank') !!}><p class="help" id="s-bank-help">As the statement prints it.{{ $card ? ' A minus if the card company owed you.' : '' }}</p>@include('books.partials.field-error', ['id' => 's-bank'])</div>
                <div class="field"><span class="field-label">The books' balance on that date</span><div class="readonly-value num">{{ $known ? BankPages::balance($account, $books) : 'Give a date' }}</div></div>
            </div>

            <h2 class="field-label">What had the bank not shown yet?</h2>
            @if ($known)
                <p class="help">Tick what was in the books by {{ Figures::words($form->date) }} and not on the {{ $card ? 'card\'s' : 'bank\'s' }} statement: {{ $card ? 'charges not posted, payments on their way' : 'checks not cashed, deposits on their way' }}. Everything not ticked counts as settled.</p>
            @endif
            @if ($items === [])
                <p>{{ $known ? "Nothing is on {$name} up to that day." : 'The lines to tick are listed once the date can be read.' }}</p>
            @else
                <table class="amount-table rtable money-lines tick-table narrow-tick">
                    <caption class="visually-hidden">Lines of {{ $name }} up to {{ Figures::words($form->date) }}{{ $earlier === null ? '' : ', the newest month' }}</caption>
                    <thead><tr><th scope="col" class="c-tick"><span class="visually-hidden">Outstanding</span></th><th scope="col">In the books</th><th scope="col">Date</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($items as $index => $item)
                            @php($id = $lines[$index]->id)
                            <tr>
                                <td class="c-tick"><label class="choice"><input type="checkbox" name="out[]" value="{{ $id }}" @checked(in_array($id, $form->ticked, true))><span class="hide-wide">Outstanding<span class="visually-hidden">: {{ $item['name'] }}, {{ Figures::words($item['date']) }}, {{ Settling::plain($item['amount']) }}</span></span></label></td>
                                <td class="lead">{{ $item['name'] }}<span class="m-sub">{{ $item['words'] }}</span></td>
                                <td data-label="Date"><time datetime="{{ $item['date'] }}">{{ Figures::short($item['date']) }}</time></td>
                                <td class="num main-amount" data-label="Amount">{{ Settling::plain($item['amount']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            @if ($earlier !== null)
                <div class="lines-actions"><button type="submit" class="button secondary small" name="action" value="months">Show {{ Dates::parse($earlier)->format('F Y') }} and earlier</button></div>
            @endif

            <h2 class="field-label">Older than the books</h2>
            @if ($form->rows === [])
                <p class="help">{{ $card ? 'A charge' : 'A check written' }} before the books began, and still not {{ $card ? 'on a statement' : 'cashed' }}, is typed here.</p>
            @else
                <p class="help" id="o-help">An item from before the books began, already inside the opening balance. It posts nothing and can be matched when the bank shows it. A minus for {{ $card ? 'a charge' : 'a check you wrote' }}.</p>
            @endif
            @foreach ($form->rows as $index => $row)
                @php($n = $index + 1)
                <div class="form-grid old-item" role="group" aria-label="Old item {{ $n }}">
                    <div class="field"><label for="o{{ $n }}-date">Date, old item {{ $n }}</label><input type="date" id="o{{ $n }}-date" name="old[{{ $index }}][date]" value="{{ $row['date'] }}" {!! $problems->attributes("o{$n}-date") !!} @if ($form->startAt === $n) autofocus @endif>@include('books.partials.field-error', ['id' => "o{$n}-date"])</div>
                    <div class="field"><label for="o{{ $n }}-number">Check number, old item {{ $n }}</label><input id="o{{ $n }}-number" name="old[{{ $index }}][number]" maxlength="100" autocomplete="off" value="{{ $row['number'] }}" {!! $problems->attributes("o{$n}-number") !!}>@include('books.partials.field-error', ['id' => "o{$n}-number"])</div>
                    <div class="field"><label for="o{{ $n }}-amount">Amount, old item {{ $n }}</label><input class="amount-in" id="o{{ $n }}-amount" name="old[{{ $index }}][amount]" inputmode="decimal" autocomplete="off" value="{{ $row['amount'] }}" {!! $problems->attributes("o{$n}-amount") !!}>@include('books.partials.field-error', ['id' => "o{$n}-amount"])</div>
                </div>
            @endforeach
            <div class="lines-actions">
                <button type="submit" class="button secondary small" name="action" value="add">{{ Icon::svg('plus') }}<span>Add an old item</span></button>
                @foreach ($form->rows as $index => $row)
                    <button type="submit" class="button secondary small" name="action" value="remove-{{ $index + 1 }}">Remove old item {{ $index + 1 }}</button>
                @endforeach
            </div>

            @if ($sums !== null)
                <dl class="figure-rows doc-totals">
                    <div><dt>The books' balance</dt><dd>{{ BankPages::balance($account, $sums->books) }}</dd></div>
                    <div><dt>Less what was outstanding ({{ Settling::plain($side($sums->outstanding)) }})</dt><dd>{{ $side($sums->outstanding) < 0 ? '+' : '' }}{{ Settling::plain(-$side($sums->outstanding)) }}</dd></div>
                    <div class="total-fig"><dt>What the {{ $card ? 'card\'s' : 'bank\'s' }} balance comes to</dt><dd>{{ BankPages::balance($account, $sums->comesTo()) }}</dd></div>
                    <div><dt>The {{ $card ? 'card\'s' : 'bank\'s' }} balance, as typed</dt><dd>{{ $sums->bank === null ? 'Not given yet' : BankPages::balance($account, $sums->bank) }}</dd></div>
                </dl>
                @if ($sums->bank !== null)
                    <p class="final-line">{{ Icon::svg($sums->agree() ? 'check' : 'alert') }}<span>{{ $sums->agree() ? 'The two agree.' : 'The two are '.Settling::words(abs((int) $sums->difference())).' apart.' }}</span></p>
                @endif
            @endif

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="start">Start {{ $name }}</button>
                <button type="submit" class="button secondary" name="action" value="sums">Update the sums</button>
                <a class="button secondary" href="{{ route('bank') }}">Cancel</a>
            </div>
            <p class="help">A start can be taken off while no line of the account is matched and no statement is reconciled. While it stands, an entry it counts as settled cannot be reversed or voided, the opening balances among them.</p>
            @if ($numberKept)
                <p class="help">An account number from {{ $name }}'s files is still kept. <a href="{{ route('bank.file-number', $account) }}">Forget it</a> if it was the wrong account's.</p>
            @endif
        </form>
    </div>
@endsection
