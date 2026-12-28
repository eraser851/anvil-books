@extends('anvil-ui::layouts.app')

{{--
    Close a fiscal year (CloseController@year; mockups/books-0.6, year-close and
    year-close-blocked).
      year, start, end   the fiscal year
      checklist          YearClose::checklist(): key => YearCloseResult
      closedThrough      the lock date, or null
      alreadyClosed      whether the lock is on or after the year's end
      ended              whether the year's last day has passed
      totals             the trial balance's totals at the year's end
      drafts             unposted drafts dated in the year
      openBills          the bills still open at the year's end: count, owed_minor; or null while bills have no start date
      opening            the opening entry, or null
      entries, first, last  the ledger's entries, for the check's line
      netIncome          the year's net income
      retainedEarnings   retained earnings on nextStart: the net income of every year up to and including this one
      nextStart          the first day of the next year
      refused            what the last attempt refused
--}}

@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $passes = collect($checklist)->every(fn ($result) => $result->passes);
    $failing = collect($checklist)->reject(fn ($result) => $result->passes)->keys()->all();
    $sum = fn ($draft): string => Money::sum($draft->lines->map(fn ($line) => Money::ofMinor(max(0, (int) $line->amount_minor)))->all())->plain();
    $why = ['trial_balance_balances' => 'the trial balance does not balance', 'drafts_dated_in_year' => 'a draft is dated in the year', 'opening_entry_exists' => 'there is no opening entry', 'fingerprint_check_passes' => 'the ledger check found a problem'];
@endphp

@section('title', "Close the year {$year}")
@section('eyebrow', 'Close the books')
@section('heading', "Close the year {$year}")

@section('content')
    <p class="page-lead">The <span class="term">year close</span> locks every date through <time datetime="{{ $end }}">{{ Figures::words($end) }}</time> after four checks. No closing entry is posted: retained earnings are worked out from the year's net income on every report.</p>
    <div class="stack-lg">
        @if ($refused !== [])
            <div class="notice danger error-summary" role="alert"><strong>The year wasn't closed.</strong><ul>@foreach ($refused as $sentence)<li>{{ $sentence }}</li>@endforeach</ul></div>
        @endif
        @include('books.partials.lock-line', ['through' => $closedThrough])
        <section class="panel" aria-labelledby="yc-check">
            <div class="panel-heading"><div><h2 id="yc-check">Before closing</h2></div></div>
            <ul class="checklist">
                @foreach ($checklist as $key => $result)
                    <li class="{{ $result->passes ? 'pass' : 'fail' }}"><span class="mark">{{ Icon::svg($result->passes ? 'check' : 'cross') }}<span class="visually-hidden">{{ $result->passes ? 'Passes:' : 'Fails:' }}</span></span>
                        @switch($key)
                            @case('trial_balance_balances')
                                <span class="what">The trial balance balances</span><span class="found">@if ($result->passes){{ $totals['debits']->plain() }} each side on <time datetime="{{ $end }}">{{ Figures::words($end) }}</time>.@else Debits {{ $totals['debits']->plain() }} and credits {{ $totals['credits']->plain() }} on <time datetime="{{ $end }}">{{ Figures::words($end) }}</time>. Run the ledger check.@endif</span>
                                @break
                            @case('drafts_dated_in_year')
                                <span class="what">No draft is dated in {{ $year }}</span><span class="found">@if ($result->passes)None.@elseif ($drafts->count() === 1)1 draft is dated <time datetime="{{ $drafts[0]->entry_date }}">{{ Figures::words($drafts[0]->entry_date) }}</time>: <a href="{{ route('journal.edit', $drafts[0]) }}">{{ $drafts[0]->memo !== null && $drafts[0]->memo !== '' ? $drafts[0]->memo : 'a draft with no memo' }}</a>, {{ $sum($drafts[0]) }}. Post it or discard it, then close.@else{{ $drafts->count() }} drafts are dated in {{ $year }}:@foreach ($drafts as $draft) <a href="{{ route('journal.edit', $draft) }}">{{ $draft->memo !== null && $draft->memo !== '' ? $draft->memo : 'a draft with no memo' }}</a> (<time datetime="{{ $draft->entry_date }}">{{ Figures::short($draft->entry_date) }}</time>), {{ $sum($draft) }}{{ $loop->last ? '.' : ';' }}@endforeach Post them or discard them, then close.@endif</span>
                                @break
                            @case('opening_entry_exists')
                                <span class="what">The opening entry exists</span><span class="found">@if ($opening !== null)<a class="entry-no" href="{{ route('journal.entry', $opening) }}">{{ $opening->number }}</a>, dated <time datetime="{{ $opening->entry_date }}">{{ Figures::words($opening->entry_date) }}</time>.@else There is no opening entry yet. <a href="{{ route('opening') }}">Opening balances</a>@endif</span>
                                @break
                            @case('fingerprint_check_passes')
                                <span class="what">The ledger check passes</span><span class="found">@if ($result->passes){{ Figures::count($entries, 'entry', 'entries') }}@if ($opening !== null), <a class="entry-no" href="{{ route('journal.entry', $opening) }}">{{ $opening->number }}</a>@endif @if ($last !== null)and {{ $first }} to <a class="entry-no" href="{{ route('journal.entry', $last) }}">{{ $last->number }}</a>@endif: every fingerprint matches and every entry balances.@else{{ $result->problem }} <a href="{{ route('about.show') }}#ledger-check">The ledger check</a>@endif</span>
                                @break
                            @default
                                <span class="what">{{ $key }}</span><span class="found">{{ $result->problem ?? 'Passes.' }}</span>
                        @endswitch
                    </li>
                @endforeach
            </ul>
            @if ($openBills !== null)
                <p class="sign-rule">@if ($openBills['count'] === 0)No bill is open on <time datetime="{{ $end }}">{{ Figures::words($end) }}</time>.@else{{ Figures::count($openBills['count'], 'bill is', 'bills are') }} open on <time datetime="{{ $end }}">{{ Figures::words($end) }}</time>, {{ Settling::words($openBills['owed_minor']) }} in all: <a href="{{ route('expenses.owed', ['date' => $end]) }}">What you owe</a>. That stops nothing: a bill counts in the year of its own date, and can be paid in the next.@endif</p>
            @endif
        </section>
        @if ($alreadyClosed)
            <section class="panel" aria-labelledby="yc-done">
                <div class="panel-heading"><div><h2 id="yc-done">The year {{ $year }} is closed</h2></div></div>
                <p>The books are closed through its last day. To change something in it, <a href="{{ route('close.reopen') }}">reopen the books</a>, with a reason.</p>
            </section>
        @elseif (! $ended)
            <section class="panel" aria-labelledby="yc-wait">
                <div class="panel-heading"><div><h2 id="yc-wait">Close the year</h2></div></div>
                <p class="disabled-note">{{ $year }} can be closed after <time datetime="{{ $end }}">{{ Figures::words($end) }}</time> has passed.</p>
            </section>
        @elseif ($passes)
            <section class="panel" aria-labelledby="yc-do">
                <div class="panel-heading"><div><h2 id="yc-do">Close the year</h2></div></div>
                <dl class="figure-rows"><div><dt>Net income of {{ $year }}</dt><dd>{{ Figures::bracketed($netIncome) }}</dd></div><div><dt>Retained earnings from {{ Figures::words($nextStart) }}</dt><dd>{{ Figures::bracketed($retainedEarnings) }}, worked out</dd></div></dl>
                <p class="card-foot">Reopening later is possible, with a reason; it changes nothing in the ledger.</p>
                @can('close-books')
                    <form method="post" action="{{ route('close.year.store', $year) }}" class="cluster">@csrf<button type="submit" class="button primary">Close {{ $year }} through {{ Figures::words($end) }}</button></form>
                @endcan
            </section>
        @else
            <section class="panel danger-edge" aria-labelledby="yc-blocked">
                <div class="panel-heading"><div><h2 id="yc-blocked">Close the year</h2></div></div>
                <p class="disabled-note">{{ $year }} can be closed when every check passes. {{ count($failing) === 1 ? 'One doesn\'t: ' : count($failing).' don\'t: ' }}{{ implode('; ', array_map(fn ($key) => $why[$key] ?? $key, $failing)) }}.</p>
                @if (in_array('drafts_dated_in_year', $failing, true) && $drafts->isNotEmpty())
                    <div class="cluster"><a class="button primary" href="{{ $drafts->count() === 1 ? route('journal.edit', $drafts->first()) : route('journal.drafts') }}">{{ $drafts->count() === 1 ? 'Open the draft' : 'Open the drafts' }}</a></div>
                @endif
            </section>
        @endif
    </div>
@endsection
