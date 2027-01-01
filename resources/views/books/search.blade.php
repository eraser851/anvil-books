@extends('anvil-ui::layouts.app')

{{--
    Search (SearchController; mockups/books-0.14: BM387 to BM392, and BM405 on a phone): what to
    search for, and what was found, each kind of document under its own heading.
      text      App\Search\SearchText: what was typed
      found     App\Search\SearchReading, or null with nothing typed or something refused
      problems  App\Http\Books\Problems
      typed     from, to: as asked for
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')

@php
    $chips = ['Accepted' => 'ok', 'Open' => 'accent', 'Out of date' => 'warn'];
    $query = array_filter(['q' => $text->shown(), ...$typed], static fn (string $value): bool => $value !== '');
    $dates = $found === null ? [] : array_filter(['from' => $found->from, 'to' => $found->to]);
@endphp

@section('title', $text->isEmpty() ? 'Search' : 'Search: '.$text->shown())
@section('heading', 'Search')

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'Nothing was searched.'])

        <form class="report-controls panel-inset find-controls" method="get" action="{{ route('search') }}" aria-label="What to search for" novalidate>
            <div class="field wide"><label for="s-q">Search for</label><input id="s-q" type="search" name="q" value="{{ $text->shown() }}" autocomplete="off" {!! $problems->attributes('s-q') !!}>@include('books.partials.field-error', ['id' => 's-q'])</div>
            <div class="field"><label for="s-from">From (optional)</label><input id="s-from" type="date" name="from" value="{{ $typed['from'] }}" {!! $problems->attributes('s-from') !!}>@include('books.partials.field-error', ['id' => 's-from'])</div>
            <div class="field"><label for="s-to">To (optional)</label><input id="s-to" type="date" name="to" value="{{ $typed['to'] }}" {!! $problems->attributes('s-to') !!}>@include('books.partials.field-error', ['id' => 's-to'])</div>
            <button type="submit" class="button primary">Search</button>
            @if ($typed['from'] !== '' || $typed['to'] !== '')
                <a class="button secondary" href="{{ route('search', $text->shown() === '' ? [] : ['q' => $text->shown()]) }}">All dates</a>
            @endif
        </form>

        @if ($found !== null && $found->count === 0 && $found->contactCount === 0)
            <section class="panel empty-state" aria-label="Nothing found">
                {{ Icon::svg('search') }}
                <p role="status"><strong>Nothing matches “{{ $text->typed }}”@foreach ($dates as $word => $date) {{ $word }} <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>@endforeach.</strong></p>
                <p>Search looks at numbers, check numbers, names, memos, line descriptions, the reason for a void and exact amounts. Try fewer words, the full amount (such as 412.50), or a name.</p>
            </section>
        @elseif ($found !== null)
            @php
                $counts = [
                    ...($found->count > 0 || $found->contactCount === 0 ? [Figures::count($found->count, 'result', 'results')] : []),
                    ...($found->contactCount > 0 ? [Figures::count($found->contactCount, 'contact', 'contacts')] : []),
                ];
            @endphp
            <p class="page-lead" role="status"><strong>{{ implode(' and ', $counts) }}</strong> for “{{ $text->typed }}”@foreach ($dates as $word => $date) {{ $word }} <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>@endforeach.@if ($found->lastPage > 1) Showing {{ $found->first() }} to {{ $found->last() }}.@endif</p>

            @if ($found->contacts !== [])
                <section class="panel" aria-labelledby="k-contacts">
                    <div class="panel-heading"><div><h2 id="k-contacts">Contacts</h2></div></div>
                    <ul class="defs">
                        @foreach ($found->contacts as $contact)
                            <li><a href="{{ route('contacts.show', $contact['id']) }}">{{ $contact['name'] }}</a>: {{ $contact['is'] }}</li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @foreach ($found->groups as $number => $group)
                <section class="panel" aria-labelledby="k-{{ $number + 1 }}">
                    <div class="panel-heading"><div><h2 id="k-{{ $number + 1 }}">{{ $group['group'] }}</h2>@if (count($group['results']) < $group['count'])<p class="muted small">{{ count($group['results']) }} of {{ $group['count'] }} on this page</p>@endif</div></div>
                    <table class="amount-table rtable found-table">
                        <caption class="visually-hidden">{{ $group['group'] }} found</caption>
                        <thead><tr><th scope="col" class="w-no">Number</th><th scope="col" class="w-date">Date</th><th scope="col">Who and what</th><th scope="col">Found in</th><th scope="col" class="num w-amount">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($group['results'] as $result)
                                <tr>
                                    <td class="lead"><a class="entry-no" href="{{ route($result->kind->route(), $result->id) }}">{{ $result->name }}</a>@if ($result->theirNumber !== null) <span class="doc-ref">Their number {{ $result->theirNumber }}</span>@endif @if ($result->state !== '') <span class="chip {{ $chips[$result->state] ?? 'off' }}">{{ $result->state }}</span>@endif</td>
                                    <td data-label="Date"><time datetime="{{ $result->date }}">{{ Figures::short($result->date) }}</time></td>
                                    <td class="full" data-label="Who and what">{{ $result->who }}@if ($result->what !== '')<span class="why">{{ $result->what }}</span>@endif</td>
                                    <td class="full" data-label="Found in">{{ $result->foundIn }}</td>
                                    <td class="num main-amount" data-label="Amount">{{ Settling::plain($result->totalMinor) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>
            @endforeach

            @if ($found->lastPage > 1)
                <nav class="pager" aria-label="Pages of results">
                    <p>Results {{ $found->first() }} to {{ $found->last() }} of {{ $found->count }}.</p>
                    <div class="cluster">
                        @if ($found->page > 1)
                            <a class="button secondary small" href="{{ route('search', [...$query, 'page' => $found->page - 1]) }}">Page {{ $found->page - 1 }}</a>
                        @endif
                        @if ($found->page < $found->lastPage)
                            <a class="button secondary small" href="{{ route('search', [...$query, 'page' => $found->page + 1]) }}">Page {{ $found->page + 1 }}</a>
                        @endif
                    </div>
                </nav>
            @endif
        @endif
    </div>
@endsection
