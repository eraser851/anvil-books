@extends('anvil-ui::layouts.app')

{{--
    "Post these two entries?" (DraftsController@confirm; mockups/books-0.12, journal-question):
    what a draft with a date in "Reverse on" posts, both entries line by line.
      draft            App\Models\JournalDraft
      entry, reversal  each: date (or null while the draft has none), lines (code, account, contact, debit, credit, memo)
      ahead            whether the reversal's date is still to come
      problems         App\Http\Books\Problems: what stops the two, in place of the button
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')

@section('title', 'Post these two entries?')
@section('eyebrow', 'New journal entry')
@section('heading', 'Post these two entries?')

@section('content')
    <div class="stack-lg">
        @if ($problems->any())
            <div class="notice danger error-summary" role="alert"><strong>These entries can't be posted.</strong>@foreach ($problems->summary() as $problem)<p>{{ $problem['text'] }}</p>@endforeach</div>
        @endif
        <section class="panel" aria-labelledby="cf-what">
            <h2 id="cf-what" class="visually-hidden">What it does</h2>
            <dl class="entry-facts">
                <div><dt>Memo</dt><dd>{{ $draft->memo }}</dd></div>
                <div><dt>The entry</dt><dd>@if ($entry['date'] !== null)<time datetime="{{ $entry['date'] }}">{{ Figures::words($entry['date']) }}</time>@else No date @endif</dd></div>
                <div><dt>Its reversal</dt><dd><time datetime="{{ $reversal['date'] }}">{{ Figures::words($reversal['date']) }}</time></dd></div>
                <div><dt>Amount</dt><dd>{{ Money::sum(array_column($entry['lines'], 'debit'))->format() }}</dd></div>
            </dl>
            @unless ($problems->any())
                <ul class="defs">
                    <li>Both are posted now, together or not at all, and each page names the other.</li>
                    @if ($ahead)
                        <li>The second is dated ahead: it counts from <time datetime="{{ $reversal['date'] }}">{{ Figures::words($reversal['date']) }}</time>, and you do not have to remember it.</li>
                    @else
                        <li>The second counts from <time datetime="{{ $reversal['date'] }}">{{ Figures::words($reversal['date']) }}</time>.</li>
                    @endif
                    <li>An entry is reversed once. If this turns out wrong{{ $ahead ? ' before then' : '' }}, correct it with a new entry.</li>
                    <li><strong>Posted entries are final: nothing changes or deletes them.</strong></li>
                </ul>
            @endunless
            @if ($problems->any())
                <div class="cluster form-actions"><a class="button primary" href="{{ route('journal.edit', $draft) }}">Back to the draft</a></div>
            @else
                <form method="post" action="{{ route('journal.post', $draft) }}" aria-label="Post these two entries?">
                    @csrf
                    <input type="hidden" name="version" value="{{ $draft->version }}">
                    <div class="cluster form-actions"><button type="submit" class="button primary">Post both</button><a class="button secondary" href="{{ route('journal.edit', $draft) }}">Back to the draft</a></div>
                </form>
            @endif
        </section>
        @foreach (['q-one' => ['The entry', $entry], 'q-two' => ['Its reversal', $reversal]] as $id => [$which, $one])
            <section class="panel" aria-labelledby="{{ $id }}">
                <div class="panel-heading"><div><p class="eyebrow">{{ $which }}</p><h2 id="{{ $id }}">@if ($one['date'] !== null)<time datetime="{{ $one['date'] }}">{{ Figures::words($one['date']) }}</time>@else No date @endif</h2></div></div>
                @include('books.journal.lines-table', ['caption' => $one['date'] === null ? 'The lines of the entry' : 'The lines dated '.Figures::words($one['date']), 'lines' => $one['lines']])
            </section>
        @endforeach
    </div>
@endsection
