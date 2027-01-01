@extends('anvil-ui::layouts.app')

{{--
    Settings > History (HistoryController; mockups/books-0.14: BM393, BM394 and BM396, and BM406 on
    a phone): what was recorded and changed, newest first, each a link to all of it.
      group     App\History\Group, or null for everything
      from, to  the local days asked for, or null
      page      App\History\Page, or null when a date was refused
      told      array<int, array{sentence, who}> by the record's id
      problems  App\Http\Books\Problems
      typed     from, to: as asked for
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\History\Group')
@use('App\Http\Books\Figures')
@use('App\Http\Books\HistoryWords')

@php
    $filtered = $group !== null || $typed['from'] !== '' || $typed['to'] !== '';
    $query = array_filter(['what' => $group?->value, ...$typed], static fn (?string $value): bool => $value !== null && $value !== '');
@endphp

@section('title', 'History')
@section('eyebrow', 'Settings')
@section('heading', 'History')

@section('content')
    <p class="page-lead">What was recorded and changed, when, and by whom. Nothing here can be edited or removed, and no password or full account number is kept in it.</p>

    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'No changes are shown.'])

        <form class="report-controls panel-inset find-controls" method="get" action="{{ route('history') }}" aria-label="Which changes" novalidate>
            <div class="field wide"><label for="h-what">What</label><select id="h-what" name="what"><option value="">Everything</option>@foreach (Group::cases() as $choice)<option value="{{ $choice->value }}" @selected($choice === $group)>{{ $choice->label() }}</option>@endforeach</select></div>
            <div class="field"><label for="h-from">From (optional)</label><input id="h-from" type="date" name="from" value="{{ $typed['from'] }}" {!! $problems->attributes('h-from') !!}>@include('books.partials.field-error', ['id' => 'h-from'])</div>
            <div class="field"><label for="h-to">To (optional)</label><input id="h-to" type="date" name="to" value="{{ $typed['to'] }}" {!! $problems->attributes('h-to') !!}>@include('books.partials.field-error', ['id' => 'h-to'])</div>
            <button type="submit" class="button secondary">Show</button>
            @if ($filtered)
                <a class="button secondary" href="{{ route('history') }}">Show everything</a>
            @endif
        </form>

        @if ($page !== null && $page->lines->isEmpty())
            <section class="panel empty-state" aria-label="Nothing found">
                {{ Icon::svg('journal') }}
                <p role="status"><strong>{{ HistoryWords::none($group, $from, $to) }}</strong></p>
                @if ($filtered)
                    <p>{{ $from === null && $to === null ? 'Choose another kind of change.' : 'Choose other dates or another kind of change.' }}</p>
                    <div class="cluster"><a class="button secondary" href="{{ route('history') }}">Show everything</a></div>
                @endif
            </section>
        @elseif ($page !== null)
            <section class="panel" aria-labelledby="h-changes">
                <div class="panel-heading"><div><h2 id="h-changes">{{ $page->count === null ? 'Newest first' : HistoryWords::heading($group, $from, $to, $page->count) }}</h2></div></div>
                <table class="amount-table rtable history-table">
                    <caption class="visually-hidden">Changes, newest first</caption>
                    <thead><tr><th scope="col">When</th><th scope="col">What happened</th><th scope="col">Who</th></tr></thead>
                    <tbody>
                        @foreach ($page->lines as $line)
                            @php($at = Clock::local($line->happened_at))
                            <tr>
                                <td class="full" data-label="When"><time datetime="{{ $at->format('Y-m-d\TH:i') }}">{{ Figures::short($at->format('Y-m-d')) }}</time>, {{ $at->format('g:i A') }}</td>
                                <td class="full lead"><a href="{{ route('history.show', $line->id) }}">{{ $told[$line->id]['sentence'] }}</a></td>
                                <td data-label="Who">{{ $told[$line->id]['who'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>

            @if ($page->hasOlder || $page->number > 1)
                <nav class="pager" aria-label="Pages of changes">
                    <p>Changes {{ number_format($page->first()) }} to {{ number_format($page->last()) }}{{ $page->number === 1 ? ', the newest' : ($page->hasOlder ? '' : ', the oldest') }}.</p>
                    <div class="cluster">
                        @if ($page->number > 1)
                            <a class="button secondary small" href="{{ route('history', $page->number === 2 ? $query : [...$query, 'page' => $page->number - 1]) }}">Newer changes</a>
                        @endif
                        @if ($page->hasOlder)
                            <a class="button secondary small" href="{{ route('history', [...$query, 'page' => $page->number + 1]) }}">Older changes</a>
                        @endif
                    </div>
                </nav>
            @endif
        @endif
    </div>
@endsection
