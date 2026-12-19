@extends('anvil-ui::layouts.app')

{{--
    The opening balances form (OpeningController; mockups/books-0.6, opening-form and
    opening-unbalanced).
      form        App\Http\Books\EntryForm
      problems    App\Http\Books\Problems
      accounts    list of [id, label]
      contacts    list of [id, label]
      totals      App\Opening\OpeningTotals of the lines as typed
      choice      "obe" or "fix": what to do with a difference
      correcting  whether the form corrects the standing opening entry
--}}

@use('Anvil\Ui\Icon')

@section('title', $correcting ? 'Correct the opening balances' : 'Opening balances')
@section('heading', 'Accounts')

@section('content')
    <p class="page-lead">The <span class="term">opening entry</span> carries every balance from before your books start: one entry, dated on your start date.</p>
    @include('books.accounts.tabs', ['current' => 'opening'])
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => $correcting ? 'The opening entry wasn\'t corrected.' : 'The opening entry wasn\'t posted.'])

        @if ($correcting)
            <div class="notice info" role="status"><strong>Correcting the opening entry.</strong> Posting reverses the one that stands and enters these lines in its place, while its date is in open books.</div>
        @endif

        <form method="post" action="{{ route('opening.store') }}" class="panel" novalidate aria-label="Opening balances" data-entry-form>
            @csrf
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <div class="entry-head">
                <div class="field"><label for="entry-date">Start date</label><input type="date" id="entry-date" name="date" value="{{ $form->date }}" aria-describedby="ob-date-help{{ $problems->field('entry-date') !== null ? ' entry-date-error' : '' }}" @if ($problems->field('entry-date') !== null) aria-invalid="true" @endif><p class="help" id="ob-date-help">Nothing but this entry can be dated before it.</p>@include('books.partials.field-error', ['id' => 'entry-date'])</div>
                <div class="field"><label for="entry-memo">Memo</label><textarea id="entry-memo" name="memo" rows="2" maxlength="500">{{ $form->memo }}</textarea></div>
            </div>

            @include('books.partials.entry-lines')

            <div class="lines-actions">
                <button type="submit" class="button secondary small" name="action" value="add" data-add-line>{{ Icon::svg('plus') }}<span>Add a line</span></button>
                <button type="submit" class="button secondary small" name="action" value="totals" data-update-totals>Update totals</button>
                @unless ($correcting)<a href="{{ route('opening.import') }}">Import a trial balance instead</a>@endunless
            </div>

            @include('books.partials.balance-bar', ['totals' => ['debits' => $totals->debits, 'credits' => $totals->credits, 'difference' => $totals->difference->abs()]])
            @include('books.opening.difference')

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="post">{{ $correcting ? 'Post the corrected entry' : 'Post the opening entry' }}</button>
                <a class="button secondary" href="{{ route('opening') }}">Cancel</a>
            </div>
        </form>

        <section class="panel" aria-labelledby="ob-help">
            <div class="panel-heading"><div><p class="eyebrow">How to fill it</p><h2 id="ob-help">From your last balance sheet</h2></div></div>
            <ul class="defs">
                <li>Enter each account's balance on the day before your start date, on its side: assets as debits; liabilities and equity as credits; accumulated depreciation as a credit.</li>
                <li>Split receivables and payables by contact, one line each, so who owes what is right from the first day.</li>
                <li>What is left after assets and liabilities is the owner's stake. If you don't know it, leave it out: the difference can go to opening balance equity, named and visible.</li>
            </ul>
        </section>
    </div>
@endsection
