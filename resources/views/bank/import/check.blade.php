@extends('anvil-ui::layouts.app')

{{--
    What comes in (mockups/books-0.9, import-check, import-alike, import-nothing and import-reused-id): every
    line of the file in one of five groups, in the order of answer 11, new lines ticked. When every line
    looks like one already here, "Leave them all out" is the first button (answer 12).
      check  App\Http\Banking\ImportCheck
      read   App\Banking\ReadStatement
      account, file, form, problems  as every step's (ImportFileController)
--}}

@use('App\Banking\LineGroup')
@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\ImportCheck')
@use('App\Http\Banking\ImportForm')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Support\BooksIcons')

@php
    $name = BankPages::account($account);
    $total = count($check->preview->lines);
    $span = $check->span();
    $nothing = $check->nothingNew();
    $allAlike = $check->allAlike();
    $before = $check->importedBefore();
    $fresh = ! $form->whole;
    $lines = static fn (int $count): string => Figures::count($count, 'line', 'lines');
    $n = array_map(count(...), $check->groups);
    $counts = [
        [LineGroup::New, 'new'.($n['new'] > 0 ? ', ticked' : '')],
        [LineGroup::LooksAlike, $n['looks_alike'] === 1 ? 'looks like a line already here' : 'look like lines already here'],
        [LineGroup::AlreadyHere, 'already here'],
        [LineGroup::BeforeStart, 'on or before the bank start'],
        [LineGroup::Reconciled, 'in a reconciled statement'],
    ];
    $heading = $nothing ? 'Nothing new in this file' : 'Check what comes in';
    $reused = $check->reusedIds();
    $notRead = $check->notRead();
@endphp

@section('title', $heading)
@section('eyebrow', 'Import a file')
@section('heading', $heading)

@section('content')
    @if ($allAlike)
        <p class="page-lead">{{ $check->otherFormat() ? 'This file is in another format from the ones before it, so no line can be recognized for certain.' : 'Every line of the file has the date and amount of one already here, so none is ticked.' }}</p>
    @elseif (! $nothing)
        <p class="page-lead">Every line of the file is in one of the five groups. Only ticked lines are brought in.</p>
    @endif
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'Nothing was brought in.'])
        <p class="lock-line">{{ BooksIcons::svg('bank') }}<span><strong>{{ $file->name }}</strong>, for {{ $name }}: {{ $lines($total) }}@if ($span !== null), <time datetime="{{ $span[0] }}">{{ Figures::words($span[0]) }}</time>@if ($span[1] !== $span[0]) to <time datetime="{{ $span[1] }}">{{ Figures::words($span[1]) }}</time>@endif{{ '' }}@endif. @if ($read->balanceMinor !== null && $read->balanceDate !== null)The bank's balance on <time datetime="{{ $read->balanceDate }}">{{ Figures::words($read->balanceDate) }}</time>: <strong>{{ BankPages::balanceWords($account, $read->balanceMinor) }}</strong>. @endif @if ($before !== null)This same file was imported on <time datetime="{{ $before }}">{{ Figures::words($before) }}</time>.@else{{ 'Nothing is brought in yet.' }}@endif</span></p>
        <ul class="count-list">
            @foreach ($counts as [$group, $words])
                <li>@if ($n[$group->value] > 0)<a href="#g-{{ $group->value }}"><strong class="group-count">{{ number_format($n[$group->value]) }}</strong>&nbsp;{{ $words }}</a>@else<strong class="group-count">0</strong>&nbsp;{{ $words }}@endif</li>
            @endforeach
        </ul>
        @if ($notRead !== [])
            <div class="notice info" role="note"><strong>Not in these lines.</strong> @foreach ($notRead as $sentence)<p>{{ $sentence }}</p>@endforeach</div>
        @endif
        @if ($read->signsInDoubt)
            <form method="post" action="{{ route('bank.import.answer', $file->id) }}" class="panel-inset" aria-label="How purchases are written">
                @csrf
                @include('bank.import.hidden')
                <p>{{ $read->turned ? 'Every sign was turned as it was read: this file writes a purchase above zero.' : 'Signs were read as written: this file writes a purchase below zero.' }}</p>
                <div class="cluster facts-note"><button type="submit" class="button secondary small" name="action" value="signs">Answer that again</button></div>
            </form>
        @endif

        <form method="post" action="{{ route('bank.import.answer', $file->id) }}" class="stack-lg" aria-label="Lines to bring in">
            @csrf
            @include('bank.import.hidden')
            <input type="hidden" name="drawn" value="{{ ImportForm::packed($check->numbers(LineGroup::New)) }}">

            @if ($n['new'] > 0)
                <section class="panel" aria-labelledby="g-new">
                    <div class="panel-heading"><div><p class="eyebrow">Group 1 of 5</p><h2 id="g-new">New: {{ $lines($n['new']) }}</h2><p class="help">Not in Anvil Books yet. Ticked.</p></div></div>
                    @include('bank.import.lines', ['lines' => $check->drawn(LineGroup::New), 'caption' => 'New lines', 'tick' => 'in'])
                    @if ($check->more(LineGroup::New) > 0)
                        <p class="help facts-note">{{ $lines($check->more(LineGroup::New)) }} more, all new, come in as well: a page holds {{ number_format(ImportCheck::MOST['new']) }}. To choose among them, bring in a shorter span of days.</p>
                    @endif
                    @if ($reused !== [])
                        <div class="notice warning facts-note" role="note"><strong>The bank used one id for two lines.</strong> @foreach ($reused as $sentence)<p>{{ $sentence }}</p>@endforeach<p>They come in unless you untick them. Some banks reuse ids.</p></div>
                    @endif
                </section>
            @endif

            @if ($n['looks_alike'] > 0)
                <section class="panel" aria-labelledby="g-looks_alike">
                    <div class="panel-heading"><div><p class="eyebrow">Group 2 of 5</p><h2 id="g-looks_alike">{{ $n['looks_alike'] === 1 ? 'Looks like a line already here' : 'Look like lines already here' }}: {{ $lines($n['looks_alike']) }}</h2><p class="help">{{ $allAlike ? 'Each agrees with a line already here on date and amount. None is ticked.' : 'Shown side by side, and not ticked. Tick one if it is a second, real line.' }}</p></div></div>
                    <ul class="match-list two-col">
                        @foreach ($check->drawn(LineGroup::LooksAlike) as $sorted)
                            @php($line = $sorted->line)
                            @php($words = BankPages::shown($line->description, $line->memo))
                            <li>
                                @include('bank.partials.side', ['label' => 'In this file', 'lines' => [[$words, $line->date, $line->amountMinor, null, $line->checkNumber]], 'books' => false, 'why' => null])
                                @include('bank.partials.side', ['label' => 'Already in Anvil Books', 'lines' => array_map(static fn ($here): array => [BankPages::words($here), App\Ledger\Dates::plain($here->line_date), $here->amount_minor, ImportCheck::from($here), $here->check_number], $check->like($sorted)), 'books' => true, 'why' => $check->note($sorted)])
                                <label class="choice m-tick"><input type="checkbox" name="alike[]" value="{{ $line->number }}" @checked(in_array($line->number, $form->alike, true))><span>Import this one too<span class="visually-hidden">: {{ $words }}, {{ Figures::words($line->date) }}, {{ Settling::plain($line->amountMinor) }}</span></span></label>
                            </li>
                        @endforeach
                    </ul>
                    @if ($check->more(LineGroup::LooksAlike) > 0)
                        <p class="help facts-note">{{ $lines($check->more(LineGroup::LooksAlike)) }} more look alike and are left out: a page holds {{ ImportCheck::MOST['looks_alike'] }}. To choose among them, bring in a shorter span of days.</p>
                    @endif
                </section>
            @endif

            @if ($n['already_here'] > 0)
                @php($here = $check->drawn(LineGroup::AlreadyHere))
                @php($first = $nothing || count($here) <= ImportCheck::SHOWN_FIRST + 1 ? $here : array_slice($here, 0, ImportCheck::SHOWN_FIRST))
                @php($rest = array_slice($here, count($first)))
                <section class="panel" aria-labelledby="g-already_here">
                    <div class="panel-heading"><div><p class="eyebrow">Group 3 of 5</p><h2 id="g-already_here">Already here: {{ $lines($n['already_here']) }}</h2><p class="help">Left out: {{ $read->format === 'csv' ? 'the same date, amount, words and check number, as many times as here.' : 'the same date, amount and bank\'s id.' }}</p></div></div>
                    @include('bank.import.lines', ['lines' => $first, 'caption' => 'Lines already here'.($rest === [] ? '' : ', the first '.count($first)), 'tick' => 'anyway'])
                    @if ($rest !== [])
                        <details class="disclosure facts-note" @if (array_intersect(array_keys($form->anyway), array_map(static fn ($line): int => $line->line->number, $rest)) !== []) open @endif><summary>Show the other {{ count($rest) }}</summary>
                            @include('bank.import.lines', ['lines' => $rest, 'caption' => 'Lines already here, the other '.count($rest), 'tick' => 'anyway'])
                        </details>
                    @endif
                    @if ($check->more(LineGroup::AlreadyHere) > 0)
                        <p class="help facts-note">{{ $lines($check->more(LineGroup::AlreadyHere)) }} more are here already and are left out: a page holds {{ ImportCheck::MOST['already_here'] }}.</p>
                    @endif
                    <p class="help facts-note">Lines alike are counted. If the bank did take one more than Anvil Books has, tick "Import anyway".</p>
                </section>
            @endif

            @foreach ([[LineGroup::BeforeStart, 4, 'Dated on or before the bank start', 'its balance on that day already holds these.'], [LineGroup::Reconciled, 5, 'Dated inside a reconciled statement', '']] as [$group, $number, $title, $why])
                @if ($n[$group->value] > 0)
                    <section class="panel" aria-labelledby="g-{{ $group->value }}">
                        <div class="panel-heading"><div><p class="eyebrow">Group {{ $number }} of 5</p><h2 id="g-{{ $group->value }}">{{ $title }}: {{ $lines($n[$group->value]) }}</h2><p class="help">{{ $group === LineGroup::BeforeStart ? "Left out: {$name} starts after ".Figures::words($startDate).", and {$why}" : "Left out: {$name} is reconciled through ".Figures::words((string) $reconciledThrough).', and nothing is added to an agreed statement.' }}</p></div></div>
                        @include('bank.import.lines', ['lines' => $check->drawn($group), 'caption' => $title, 'tick' => null])
                        @if ($check->more($group) > 0)
                            <p class="help facts-note">{{ $lines($check->more($group)) }} more like these are left out as well.</p>
                        @endif
                        @if ($group === LineGroup::Reconciled)
                            <p class="help facts-note">To bring in a line dated there, undo the statement first.</p>
                        @endif
                    </section>
                @endif
            @endforeach

            {{-- The form's end: a server that takes fewer fields than the page holds drops the last ones, this one first. --}}
            <input type="hidden" name="end" value="1">
            <div class="cluster form-actions">
                @if ($nothing)
                    <button type="submit" class="button primary" name="action" value="back">Back to {{ $name }}</button>
                    @if ($n['already_here'] > 0)<button type="submit" class="button secondary" name="action" value="import">Import the ticked lines</button>@endif
                @elseif ($allAlike)
                    <button type="submit" class="button primary" name="action" value="leave">Leave them all out</button>
                    <button type="submit" class="button secondary" name="action" value="import">Import the ticked lines</button>
                @else
                    <button type="submit" class="button primary" name="action" value="import">Import the ticked lines</button>
                    <button type="submit" class="button secondary" name="action" value="cancel">Cancel, bring nothing in</button>
                @endif
            </div>
        </form>
        <p class="sign-rule">Bringing lines in posts nothing: no balance in the books changes. What came in and what did not are counted and kept with the import.</p>
    </div>
@endsection
