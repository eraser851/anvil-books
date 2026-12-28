@extends('anvil-ui::layouts.app')

{{--
    A posted entry (EntryController@show; mockups/books-0.6, entry-posted, entry-reversed,
    entry-reversal).
      entry          App\Models\LedgerEntry, with reversedBy and reverses
      lines          code, account, contact, debit, credit, memo
      closedThrough  the lock date, or null
      inClosedBooks  whether the entry is dated on or before it
      postedBy       the name of who posted it, or null
      copiedFrom     the entry its draft was copied from, or null
      together       whether it and its reversal were posted at once, by "Reverse on"
                     (mockups/books-0.12, entry-reversed and entry-reversal)
      repeats        whether "Repeat this" is offered (App\Http\Recurring\Repeats)
      source         the document that posted it (App\Ledger\EntrySources): before, name, url,
                     kind, correctedBy, reversal; or null
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $date = Dates::plain($entry->entry_date);
    $postedOn = Clock::local($entry->posted_at)->format('Y-m-d');
@endphp

@section('title', $entry->number)
@section('eyebrow', 'Journal entry')
@section('heading', $entry->number)
@section('actions')
    <div class="chips">
        @if ($entry->reversedBy !== null)
            <span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $entry->reversedBy) }}">{{ $entry->reversedBy->number }}</a></span>
        @endif
        @if ($entry->reverses !== null)
            <span class="chip accent">Reverses <a class="entry-no" href="{{ route('journal.entry', $entry->reverses) }}">{{ $entry->reverses->number }}</a></span>
        @endif
        @if ($inClosedBooks)
            <span class="chip">In closed books</span>
        @endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif

        @if ($entry->reversedBy !== null)
            @php($reversedOn = Dates::plain($entry->reversedBy->entry_date))
            <div class="notice warning" role="status"><strong>Reversed by <a class="entry-no" href="{{ route('journal.entry', $entry->reversedBy) }}">{{ $entry->reversedBy->number }}</a> on <time datetime="{{ $reversedOn }}">{{ Figures::words($reversedOn) }}</time>.</strong> This entry stays exactly as posted, so the reports for its date still show it; <a class="entry-no" href="{{ route('journal.entry', $entry->reversedBy) }}">{{ $entry->reversedBy->number }}</a> turned every line around on its own date.@if ($together) The two were posted together, by "Reverse on".@endif</div>
        @endif

        @if ($entry->reverses !== null)
            <div class="notice info" role="status"><strong>A reversal.</strong> Every line of <a class="entry-no" href="{{ route('journal.entry', $entry->reverses) }}">{{ $entry->reverses->number }}</a> turned around, dated <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>. It cancels <a class="entry-no" href="{{ route('journal.entry', $entry->reverses) }}">{{ $entry->reverses->number }}</a> without changing it.@if ($together) The two were posted together, by "Reverse on".@endif</div>
        @endif

        <section class="panel" aria-labelledby="facts-{{ $entry->id }}">
            <h2 id="facts-{{ $entry->id }}" class="visually-hidden">About {{ $entry->number }}</h2>
            <dl class="entry-facts">
                <div><dt>Date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>Memo</dt><dd>{{ $entry->memo }}</dd></div>
                <div><dt>Posted</dt><dd><time datetime="{{ $postedOn }}">{{ Figures::words($postedOn) }}</time>@if ($postedBy !== null) by {{ $postedBy }}@endif</dd></div>
                <div><dt>Source</dt><dd>
                    @if ($source !== null)
                        {{ $source['before'] }} @if ($source['url'] !== null)<a class="entry-no" href="{{ $source['url'] }}">{{ $source['name'] }}</a>@else{{ $source['name'] }}@endif
                    @elseif ($entry->kind === 'opening')
                        The opening balances
                    @elseif ($entry->reverses !== null)
                        The reversal of <a class="entry-no" href="{{ route('journal.entry', $entry->reverses) }}">{{ $entry->reverses->number }}</a>
                    @else
                        A journal entry draft
                    @endif
                </dd></div>
                @include('recurring.partials.made-from', ['document' => $entry])
                @include('bank.partials.at-the-bank')
                @if ($copiedFrom !== null)
                    <div><dt>Copied from</dt><dd><a class="entry-no" href="{{ route('journal.entry', $copiedFrom) }}">{{ $copiedFrom->number }}</a></dd></div>
                @endif
            </dl>
            @include('books.journal.lines-table', ['caption' => 'The lines of '.$entry->number])
            <p class="final-line">{{ Icon::svg('lock') }}<span>Posted entries are final: nothing changes or deletes them.@if ($source === null) A mistake is corrected by a reversal and a new entry.@endif</span></p>
        </section>

        @if ($entry->reverses === null)
            <section class="panel" aria-labelledby="rev-actions">
                <div class="panel-heading"><div><h2 id="rev-actions">{{ $entry->reversedBy === null && $source === null && $entry->kind !== 'opening' ? 'Reverse this entry' : 'Correcting this entry' }}</h2></div></div>
                @if ($entry->reversedBy !== null)
                    <p class="disabled-note">{{ $entry->number }} has been reversed already. An entry is reversed once.@if ($together) A correction is a new journal entry.@endif</p>
                @elseif ($source !== null)
                    <p class="disabled-note">This entry was posted by {{ lcfirst(trim($source['before'].' '.$source['name'])) }}. It is corrected from the {{ $source['kind'] }}, {{ $source['correctedBy'] }}, not reversed here.</p>
                    @if ($source['url'] !== null)
                        <div class="cluster"><a class="button secondary" href="{{ $source['url'] }}">Open {{ $source['name'] }}</a></div>
                    @endif
                @elseif ($entry->kind === 'opening')
                    <p>The opening entry is corrected on the opening balances page.</p>
                    <div class="cluster"><a class="button secondary" href="{{ route('opening') }}">Opening balances</a></div>
                @else
                    <p>A posted entry is corrected by reversing it and posting a new one.@if ($inClosedBooks) {{ $entry->number }} is dated in closed books (closed through <time datetime="{{ $closedThrough }}">{{ Figures::words($closedThrough) }}</time>), so its reversal is dated after <time datetime="{{ $closedThrough }}">{{ Figures::words($closedThrough) }}</time>.@endif</p>
                    @can('post-entries')
                        <div class="cluster"><a class="button primary" href="{{ route('journal.reverse', $entry) }}">Reverse and copy to a new draft</a><a class="button secondary" href="{{ route('journal.reverse', $entry) }}">Reverse</a></div>
                    @endcan
                @endif
            </section>
        @endif

        @if ($repeats)
            @can('post-entries')
                <section class="panel" aria-labelledby="rep-actions">
                    <div class="panel-heading"><div><h2 id="rep-actions">Repeat this entry</h2></div></div>
                    <p>For an entry that comes again. It opens a new schedule filled from {{ $entry->number }}: you say how often and from when. {{ $entry->number }} does not change.</p>
                    <div class="cluster"><a class="button secondary" href="{{ route('recurring.schedules.create', ['kind' => 'journal', 'from' => $entry->id]) }}">Repeat this</a></div>
                </section>
            @endcan
        @endif
    </div>
@endsection
