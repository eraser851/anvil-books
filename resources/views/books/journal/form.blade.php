@extends('anvil-ui::layouts.app')

{{--
    A journal entry being written (DraftsController; mockups/books-0.6, entry-draft and
    the refused states entry-unbalanced, entry-retired, entry-closed, entry-no-contact;
    mockups/books-0.12, journal-reverse-on).
      form           App\Http\Books\EntryForm
      draft          the saved draft, or null for a new entry
      problems       App\Http\Books\Problems
      problemsTitle  the summary's heading
      accounts       list of [id, label]
      contacts       list of [id, label]
      closedThrough  the lock date, or null
      copied         the entry it was copied from: number, id, reversedBy (number, id) or null
      status         a line of news (saved), or null
--}}

@use('Anvil\Ui\Icon')

@section('title', 'New journal entry')
@section('eyebrow', 'Journal')
@section('heading', 'New journal entry')
@section('actions')
    <span class="chip">Draft</span>
@endsection

@section('content')
    <p class="page-lead">A draft can be changed or discarded. It takes a number, and becomes final, only when you post it.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => $problemsTitle])

        @if ($status)
            <div class="notice success" role="status"><strong>{{ $status }}</strong></div>
        @endif

        @if ($copied !== null)
            <div class="notice info" role="status">
                @if ($copied['reversedBy'] !== null)
                    <strong>Copied from {{ $copied['number'] }},</strong> which <a class="entry-no" href="{{ route('journal.entry', $copied['reversedBy']['id']) }}">{{ $copied['reversedBy']['number'] }}</a> has reversed. Change what was wrong, then post.
                @else
                    <strong>Copied from <a class="entry-no" href="{{ route('journal.entry', $copied['id']) }}">{{ $copied['number'] }}</a>.</strong> Change what you need, then post.
                @endif
            </div>
        @endif

        @includeWhen($draft !== null, 'recurring.partials.draft-note')

        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Entries dated after it can be posted.'])

        <form method="post" action="{{ $draft === null ? route('journal.store') : route('journal.update', $draft) }}" class="panel" novalidate aria-label="Journal entry" data-entry-form>
            @csrf
            {{-- Enter in a field updates the totals: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="form_key" value="{{ $form->key }}">
            @if ($draft !== null)
                <input type="hidden" name="version" value="{{ $form->version ?? $draft->version }}">
            @endif

            <div class="entry-head">
                <div class="field"><label for="entry-date">Date</label><input type="date" id="entry-date" name="date" value="{{ $form->date }}" {!! $problems->attributes('entry-date') !!}>@include('books.partials.field-error', ['id' => 'entry-date'])</div>
                <div class="field"><label for="entry-memo">Memo</label><textarea id="entry-memo" name="memo" rows="2" maxlength="500">{{ $form->memo }}</textarea></div>
                <div class="field"><label for="entry-reverse">Reverse on</label><input type="date" id="entry-reverse" name="reverse_on" value="{{ $form->reverseOn ?? $draft?->reverse_on }}" {!! $problems->attributesWithHelp('entry-reverse') !!}><p class="help" id="entry-reverse-help">Optional, and after the entry's date.</p>@include('books.partials.field-error', ['id' => 'entry-reverse'])</div>
                <p class="help">For a cost that belongs in this month while its bill comes in the next. Posting then writes two entries: this one, and one on the later day with every line turned around.</p>
            </div>

            @include('books.partials.entry-lines')

            <div class="lines-actions">
                <button type="submit" class="button secondary small" name="action" value="add" data-add-line>{{ Icon::svg('plus') }}<span>Add a line</span></button>
                <button type="submit" class="button secondary small" name="action" value="totals" data-update-totals>Update totals</button>
            </div>

            @include('books.partials.balance-bar', ['totals' => $form->totals()])

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="post">Post</button>
                <button type="submit" class="button secondary" name="action" value="save">Save draft</button>
                <button type="submit" class="button secondary" name="action" value="discard">Discard draft</button>
            </div>
            <p class="help">With a date in "Reverse on", one question shows both entries before anything is posted.</p>
        </form>

        <section class="panel" aria-labelledby="entry-help">
            <div class="panel-heading"><div><h2 id="entry-help">Debit and credit</h2></div></div>
            <ul class="defs">
                <li><strong>Debit</strong> grows an asset or an expense, and shrinks a liability, equity or income.</li>
                <li><strong>Credit</strong> grows a liability, equity or income, and shrinks an asset or an expense.</li>
                <li>Every entry needs its debits to equal its credits, to the cent. The totals under the lines show the difference as you type.</li>
            </ul>
        </section>
    </div>
@endsection
