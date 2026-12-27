@extends('anvil-ui::layouts.app')

{{--
    An account's lines to match, each beside what it may be (AccountLinesController@toMatch; mockups/books-0.9:
    match, match-two-possible, bank-no-suggestion, bank-all-matched).
      list     App\Http\Banking\ToMatch::read(): the page's lines in their panels
      withBills  whether bills have a start date
      chart, contacts  what the rules' suggestions name, by id
      account, start, toMatchCount, balance, latest
--}}

@use('App\Banking\AccountLines')
@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\ToMatch')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $name = BankPages::account($account);
    $first = ($list['page'] - 1) * AccountLines::PER_PAGE + 1;
    $here = array_filter([
        [count($list['possible']), 'with more than one possible'],
        [count($list['none']), 'with no suggestion'],
        [count(array_unique(array_merge(...array_map(static fn (array $one): array => array_column($one['bank'], 'id'), $list['suggested'])))), 'in the suggestions'],
        [count($list['ruled']), 'a rule can record'],
    ], static fn (array $part): bool => $part[0] > 0);
@endphp

@section('title', "{$name}, to match")
@section('eyebrow', 'Bank')
@section('heading', $name)
@section('actions')
    @include('bank.accounts.actions')
@endsection

@section('content')
    <div class="stack-lg bank">
        @include('bank.accounts.head', ['current' => 'bank.account'])
        @if ($list['count'] === 0)
            <section class="panel" aria-labelledby="m-lines">
                <div class="panel-heading"><div><h2 id="m-lines">Nothing to match</h2></div></div>
                <p>Every line the bank has shown for {{ $name }} is matched, or none has been brought in yet.</p>
            </section>
        @endif

        @if ($list['possible'] !== [])
            <section class="panel" aria-labelledby="m-two">
                <div class="panel-heading"><div><h2 id="m-two">More than one possible</h2><p class="muted small">More than one answer agrees here, so each is shown and none is put first.</p></div></div>
                <ul class="match-list">
                    @foreach ($list['possible'] as $row)
                        <li id="line-{{ $row['line']->id }}">
                            @include('bank.partials.side', ['label' => 'The bank\'s line', 'lines' => BankPages::side([$row['line']])])
                            <div>
                                @foreach ($row['answers'] as $answer)
                                    @php
                                        $beside = array_values(array_filter($answer['bank'], static fn ($line): bool => $line->id !== $row['line']->id));
                                        $because = $answer['why'].($beside === [] ? '' : ' It takes'.mb_substr(BankPages::which(...$beside), 1).' as well.').(count($row['answers']) === 1 ? ' Another line of the bank agrees with it too.' : '');
                                    @endphp
                                    @include('bank.partials.books-side', ['label' => count($row['answers']) === 1 ? 'Possible' : 'Possible, '.$loop->iteration.' of '.count($row['answers']), 'items' => $answer['books'], 'why' => $because, 'confirm' => ['form' => $answer['form'], 'button' => 'Confirm this one', 'bank' => $answer['bank']]])
                                @endforeach
                                @if ($row['more'])<p class="m-why">More lines in the books agree than are listed. Choose by hand to see the others.</p>@endif
                            </div>
                            @can('reconcile-bank')<div class="m-act"><a class="button secondary small" href="{{ route('bank.match', [$account, 'line' => $row['line']->id]) }}">Choose by hand<span class="visually-hidden">{{ BankPages::which($row['line']) }}</span></a></div>@endcan
                        </li>
                    @endforeach
                </ul>
                @foreach ($list['alike'] as $group)
                    <div class="panel-inset facts-note"><p>{{ BankPages::shown($group['bank'][0]->description) }} is here twice, and so is what it may be: same amount, same day. {{ $group['why'] }} They can also be matched as one group: {{ $group['books'][0]['name'] }} and {{ $group['books'][1]['name'] }}.</p>
                        @can('reconcile-bank')<div class="cluster facts-note">@include('bank.match.confirm-one', ['form' => $group['form'], 'button' => 'Match both lines to both', 'bank' => $group['bank']])</div>@endcan
                    </div>
                @endforeach
            </section>
        @endif

        @if ($list['none'] !== [])
            <section class="panel" aria-labelledby="m-none">
                <div class="panel-heading"><div><h2 id="m-none">No suggestion</h2><p class="muted small">Record what it is, or choose lines by hand.</p></div></div>
                <ul class="match-list">
                    @foreach ($list['none'] as $row)
                        <li id="line-{{ $row['line']->id }}">
                            @include('bank.partials.side', ['label' => 'The bank\'s line', 'lines' => BankPages::side([$row['line']])])
                            <div class="m-side m-books">@if ($row['openBills'] !== null)<p class="m-label">In the books</p><p><strong>{{ $row['openBills']['title'] }}</strong></p><p class="m-why">{{ $row['openBills']['words'] }}</p>@endif<p>Nothing agrees: no unmatched line of {{ Settling::plain($row['line']->amount_minor) }} within 7 days.@if ($row['tooMany']) So many lines are near it that Anvil Books did not look for several that add up to it.@endif</p></div>
                            @can('reconcile-bank')
                                <div class="m-act"><a class="button secondary small" href="{{ route('bank.match', [$account, 'line' => $row['line']->id]) }}">Choose by hand<span class="visually-hidden">{{ BankPages::which($row['line']) }}</span></a></div>
                                <div class="m-act m-wide">@include('bank.match.record-as', ['line' => $row['line'], 'withBills' => $withBills])</div>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($list['suggested'] !== [])
            <section class="panel" aria-labelledby="m-sug">
                <div class="panel-heading"><div><h2 id="m-sug">{{ count($list['suggested']) === 1 ? 'Suggested match' : 'Suggested matches' }}</h2><p class="muted small">Lines of the bank beside what is in the books. Nothing is matched until you confirm it.</p></div>@can('reconcile-bank')@if ($list['confirm'] > 1)<a class="button primary" href="{{ route('bank.confirm', $account) }}">Confirm these {{ number_format(min($list['confirm'], ToMatch::TOGETHER)) }}</a>@endif @endcan</div>
                <ul class="match-list">
                    @foreach ($list['suggested'] as $pair)
                        <li id="line-{{ $pair['bank'][0]->id }}">
                            @include('bank.partials.side', ['label' => count($pair['bank']) === 1 ? 'The bank\'s line' : 'The bank\'s lines', 'lines' => BankPages::side($pair['bank']), 'sum' => true])
                            @include('bank.partials.books-side', ['label' => count($pair['bank']) + count($pair['books']) === 2 ? 'Suggested' : 'Suggested, together', 'items' => $pair['books'], 'why' => $pair['why']])
                            @can('reconcile-bank')<div class="m-act">@include('bank.match.confirm-one', ['form' => $pair['form'], 'button' => 'Confirm', 'bank' => $pair['bank']])<a class="button secondary small" href="{{ route('bank.match', [$account, 'line' => implode(',', array_column($pair['bank'], 'id'))]) }}">Choose by hand<span class="visually-hidden">{{ BankPages::which(...$pair['bank']) }}</span></a></div>@endcan
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($list['ruled'] !== [])
            @php($one = count($list['ruled']) === 1)
            <section class="panel" aria-labelledby="m-rule">
                <div class="panel-heading"><div><h2 id="m-rule">{{ $one ? 'A rule suggests '.App\Http\Banking\RecordWords::a($list['ruled'][0]['says']->kind) : 'Rules suggest what '.ToMatch::number(count($list['ruled'])).' lines are' }}</h2><p class="muted small">Nothing in the books agrees with {{ $one ? 'this line. It is' : 'these lines. They are' }} recorded when you say so.</p></div>@can('reconcile-bank')@if ($list['record'] > 1)<a class="button primary" href="{{ route('bank.record-each', [$account, 'seen' => min($list['record'], ToMatch::TOGETHER)]) }}">Record these {{ number_format(min($list['record'], ToMatch::TOGETHER)) }}</a>@endif @endcan</div>
                <ul class="match-list">
                    @foreach ($list['ruled'] as ['line' => $line, 'says' => $says, 'openBills' => $openBills])
                        @php($what = App\Http\Banking\RuleWords::suggestion($says, $chart, $contacts))
                        <li id="line-{{ $line->id }}">
                            @include('bank.partials.side', ['label' => 'The bank\'s line', 'lines' => BankPages::side([$line])])
                            <div class="m-side m-books"><p class="m-label">Rule {{ $says->place }} suggests</p><ul class="m-lines"><li><span class="m-what"><strong>{{ $what['name'] }}</strong><span class="m-sub">{{ $what['words'] }}</span></span><span class="m-amt num">{{ Settling::plain($line->amount_minor) }}<span class="m-dir">{{ BankPages::direction($account, $line->amount_minor) }}</span></span></li></ul><p class="m-why">{{ ucfirst($says->why) }}.</p>@if ($openBills !== null)<p class="m-why"><strong>{{ $openBills['title'] }}</strong> {{ $openBills['words'] }}</p>@endif @foreach ($says->refusals as $refusal)<p class="m-why"><strong>It can't be recorded so:</strong> {{ $refusal->sentence }}</p>@endforeach</div>
                            @can('reconcile-bank')
                                <div class="m-act">@if ($says->refusals === [])@include('bank.record.as-suggested', ['line' => $line, 'says' => $says])@endif<a class="button secondary small" href="{{ route('bank.record', [$line, $says->kind->value, 'rule' => $says->ruleId]) }}">Change it first<span class="visually-hidden">{{ BankPages::which($line) }}</span></a></div>
                                <div class="m-act m-wide">@include('bank.match.record-as', ['line' => $line, 'withBills' => $withBills])</div>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($list['count'] > 0)
            @include('bank.partials.pager', ['what' => 'Lines', 'first' => $first, 'last' => $first + $list['shown'] - 1, 'count' => $list['count'], 'page' => $list['page'], 'pages' => $list['last_page'], 'address' => static fn (int $page): string => route('bank.account', [$account, 'page' => $page])])
            <p class="sign-rule">{{ Figures::count($list['count'], 'bank line', 'bank lines') }} to match, the oldest first{{ count($here) < 2 ? '' : ': '.implode(', ', array_map(static fn (array $part): string => number_format($part[0]).' '.$part[1], $here)).($list['last_page'] > 1 ? ' on this page' : '') }}. A minus is money out of the account{{ BankPages::isCard($account) ? ': on a card, a charge' : ', as the bank writes it' }}. A line can wait as long as you like; only a statement's end needs every line matched.</p>
        @endif
    </div>
@endsection
