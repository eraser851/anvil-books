@extends('anvil-ui::layouts.app')

{{--
    How a statement stands (ReconcileController; mockups/books-0.9: reconcile-work, reconcile-off, reconcile-straddle and
    reconcile-ready). It writes nothing: the address holds the statement, and matching is done on the account's pages.
      form        App\Http\Banking\ReconcileForm
      account     App\Models\LedgerAccount
      statement   App\Banking\BankStatement
      refused     whether finishing it was asked for and could not be done
      sums, inTheBooks, compared   App\Http\Banking\StatementWords
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\StatementWords')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')

@php
    $name = BankPages::account($account);
    $unmatched = $statement->unmatched();
    $left = count($unmatched);
    $all = count($statement->lines);
    $difference = $statement->difference();
    $end = Figures::words($statement->endDate);
@endphp

@section('title', "Reconcile {$name}")
@section('eyebrow', "Bank, {$name}")
@section('heading', "Reconcile {$name}")

@section('content')
    <div class="stack-lg bank">
        @if ($refused)
            <div class="notice danger" role="alert"><strong>The statement wasn't finished.</strong> <p>What stands in the way is marked below.</p></div>
        @endif
        <p class="lock-line">{{ BooksIcons::svg('bank') }}<span>The statement ends on <strong><time datetime="{{ $statement->endDate }}">{{ $end }}</time></strong> with <strong>{{ BankPages::balance($account, $statement->closing) }}</strong>. <a href="{{ route('bank.reconcile', [$account] + $form->named() + ['change' => 1]) }}">Change these</a></span></p>

        <section class="panel" aria-labelledby="w-two">
            <div class="panel-heading"><div><p class="eyebrow">To finish</p><h2 id="w-two">Two things must hold</h2></div></div>
            <ul class="checklist">
                <li class="{{ $left === 0 ? 'pass' : 'fail' }}"><span class="mark">{{ Icon::svg($left === 0 ? 'check' : 'cross') }}<span class="visually-hidden">{{ $left === 0 ? 'Done:' : 'Not yet:' }}</span></span><span class="what">Every bank line up to {{ $end }} is matched</span><span class="found">{{ match (true) { $all === 0 => 'There is no bank line on this statement', $left === 0 => "{$all} of {$all}", $left === 1 => '1 is left to match', default => "{$left} are left to match" } }}</span></li>
                <li class="{{ $difference === 0 ? 'pass' : 'fail' }}"><span class="mark">{{ Icon::svg($difference === 0 ? 'check' : 'cross') }}<span class="visually-hidden">{{ $difference === 0 ? 'Done:' : 'Not yet:' }}</span></span><span class="what">The bank's lines add up to the closing balance</span><span class="found">{{ $difference === 0 ? BankPages::balance($account, $statement->opening).' on '.Figures::words($statement->openingDate()).', then the bank\'s lines: '.BankPages::balance($account, $statement->comesTo) : StatementWords::difference($statement) }}</span></li>
            </ul>
            @if ($statement->canBeFinished())
                <form method="post" action="{{ route('bank.reconcile.store', $account) }}" class="cluster form-actions" novalidate>
                    @csrf
                    @foreach ($form->named() as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                    <button type="submit" class="button primary" name="action" value="finish">Finish this statement</button>
                    <a class="button secondary" href="{{ route('bank.account', $account) }}">Not now</a>
                </form>
                <p class="help">Next, one question says what finishing does.</p>
            @else
                <p class="final-line">{{ Icon::svg('info') }}<span>It cannot be finished yet. You can leave this page and come back: nothing here is lost.</span></p>
            @endif
        </section>

        @if ($left > 0)
            <section class="panel" aria-labelledby="w-left">
                <div class="panel-heading"><div><p class="eyebrow">To match</p><h2 id="w-left">{{ $left === 1 ? '1 bank line is left' : "{$left} bank lines are left" }}</h2></div><a class="button primary" href="{{ route('bank.account', $account) }}">Match {{ $left === 1 ? 'it' : 'them' }}</a></div>
                <table class="amount-table rtable money-lines">
                    <caption class="visually-hidden">Bank lines to match, up to {{ $end }}</caption>
                    <thead><tr><th scope="col">The bank's line</th><th scope="col">Date</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($unmatched as $line)
                            <tr>
                                <td class="lead">{{ BankPages::shown($line->description) }}</td>
                                <td data-label="Date"><time datetime="{{ $line->date }}">{{ Figures::short($line->date) }}</time></td>
                                <td class="num" data-label="Amount">{{ Settling::plain($line->amountMinor) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full" colspan="2">Not matched yet</td><td class="num" data-label="Amount">{{ Settling::plain($statement->unmatchedTotal()) }}</td></tr></tfoot>
                </table>
            </section>
        @endif

        @if ($difference !== 0)
            @php
                $look = StatementWords::lookFor($statement);
                $from = Dates::addDays($compared['agreed'] ?? $statement->openingDate(), 1);
                $to = $compared['parted'] ?? $statement->endDate;
            @endphp
            <section class="panel" aria-labelledby="w-off">
                <div class="panel-heading"><div><p class="eyebrow">The difference</p><h2 id="w-off">{{ Settling::words(abs($difference)) }}: what to look for</h2></div></div>
                <ul class="defs">
                    <li><strong>A line missing here.</strong> {{ $look['missing'] }} that is on the statement and was not brought in.</li>
                    <li><strong>A line brought in twice.</strong> {{ $look['twice'] }} that is on the statement once.</li>
                    <li><strong>A wrong end date or closing balance.</strong> Compare both with the statement.</li>
                </ul>
                @if ($compared['days'] !== [])
                    <table class="amount-table rtable day-table facts-note">
                        <caption>@if ($compared['parted'] === null)The lines here agree with each balance the bank's files give. Look at the closing balance first.@elseif ($compared['agreed'] === null)The balances the bank's files give, beside the lines here. They are apart on {{ Figures::words($compared['parted']) }}.@else{{ 'The balances the bank\'s files give, beside the lines here.' }} They agree on {{ Figures::words($compared['agreed']) }} and are apart on {{ Figures::words($compared['parted']) }}.@endif</caption>
                        <thead><tr><th scope="col">Day</th><th scope="col" class="num">Lines here</th><th scope="col" class="num">Bank's file</th><th scope="col" class="num">Apart</th></tr></thead>
                        <tbody>
                            @foreach ($compared['days'] as $day)
                                <tr @if ($day['date'] === $compared['parted']) class="first-off" @endif>
                                    <td class="lead"><time datetime="{{ $day['date'] }}">{{ Figures::short($day['date']) }}</time>@if ($day['date'] === $compared['parted'])<span class="m-sub">The first day apart</span>@endif @if ($day['partway'])<span class="m-sub">The file's balance is from before the day's last line, or a line is here twice</span>@endif</td>
                                    <td class="num" data-label="Lines here">{{ BankPages::balance($account, $day['balance']) }}</td>
                                    <td class="num" data-label="Bank's file">{{ BankPages::balance($account, $day['bank']) }}</td>
                                    <td class="num" data-label="Apart">{{ Settling::plain(abs($day['apart'])) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
                <div class="cluster form-actions">
                    <a class="button {{ $left > 0 ? 'secondary' : 'primary' }}" href="{{ route('bank.account.lines', [$account, 'from' => $from, 'to' => $to]) }}">See the lines of {{ $from === $to ? Figures::words($to) : Figures::words($from).' to '.Figures::words($to) }}</a>
                    <a class="button secondary" href="{{ route('bank.import', ['account' => $account->id]) }}">Import a file</a>
                    <a class="button secondary" href="{{ route('bank.lines.create', ['account' => $account->id]) }}">Type a line</a>
                </div>
            </section>
        @endif

        <section class="panel" aria-labelledby="w-eq">
            <div class="panel-heading"><div><p class="eyebrow">The books and the bank</p><h2 id="w-eq">Why the two differ</h2></div></div>
            @include('bank.statements.sums')
        </section>
        <section class="panel" aria-labelledby="w-out">
            <div class="panel-heading"><div><p class="eyebrow">Outstanding</p><h2 id="w-out">In the books, not on the bank's statement</h2></div></div>
            @include('bank.statements.outstanding', ['items' => $inTheBooks['outstanding'], 'total' => $statement->outstandingTotal(), 'left' => intdiv(count($statement->undone), 2), 'caption' => 'In the books, not on the bank\'s statement'])
        </section>
        @if ($statement->straddling !== [])
            <section class="panel" aria-labelledby="w-str">
                <div class="panel-heading"><div><p class="eyebrow">The other side of the end date</p><h2 id="w-str">Matched, with its two dates apart</h2></div></div>
                @include('bank.statements.straddling', ['matches' => $statement->straddling, 'books' => $inTheBooks['straddling']])
            </section>
        @endif
    </div>
@endsection
