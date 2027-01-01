@extends('anvil-ui::layouts.app')

{{--
    One change opened (HistoryController; mockups/books-0.14: BM395): when, who, what it is about,
    what was recorded or what was there before and after, and what was recorded with it.
      opened  App\History\Opened
--}}

@use('Anvil\Core\Clock')
@use('App\History\Kinds')
@use('App\Http\Books\Figures')

@php
    $line = $opened->line;
    $at = Clock::local($line->entry->happened_at);
    $isChange = $line->changes() !== [] || $line->isUnchanged();
@endphp

@section('title', $line->title)
@section('eyebrow', 'History')
@section('heading', $line->title)

@section('content')
    <div class="stack-lg">
        <section class="panel" aria-labelledby="c-about"><h2 id="c-about" class="visually-hidden">About this change</h2>
            <dl class="entry-facts">
                <div><dt>When</dt><dd><time datetime="{{ $at->format('Y-m-d\TH:i') }}">{{ Figures::words($at->format('Y-m-d')) }}</time>, {{ $at->format('g:i A') }}</dd></div>
                <div><dt>Who</dt><dd>{{ $opened->who }}</dd></div>
                @if ($line->about !== null)
                    <div><dt>{{ $line->about->label }}</dt><dd>@if ($line->about->url !== null)<a href="{{ $line->about->url }}">{{ $line->about->text }}</a>@else{{ $line->about->text }}@endif</dd></div>
                @endif
            </dl>
        </section>

        <section class="panel" aria-labelledby="c-what">
            <div class="panel-heading"><div><h2 id="c-what">{{ $isChange ? 'Before and after' : 'What was recorded' }}</h2></div></div>
            @if (Kinds::of($line->entry->action) === null)
                <p>It was recorded by a later version of the app, and this one does not know what it means. Nothing is lost: the record is kept as it was made.</p>
            @else
                @include('books.history.told', ['told' => $line, 'caption' => 'What changed, before and after'])
            @endif
            @if ($line->changes() !== [])
                <p class="help">Only what changed is shown.</p>
            @endif
        </section>

        @if ($opened->with !== [])
            <section class="panel" aria-labelledby="c-with">
                <div class="panel-heading"><div><h2 id="c-with">Recorded with it</h2></div></div>
                <div class="stack">
                    @foreach ($opened->with as $with)
                        <div>
                            <h3 class="history-with">{{ $with->sentence }}</h3>
                            @include('books.history.told', ['told' => $with, 'caption' => $with->sentence.': before and after'])
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <div class="cluster"><a class="button secondary" href="{{ route('history') }}">Back to the history</a></div>
    </div>
@endsection
