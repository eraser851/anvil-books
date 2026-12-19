@extends('anvil-ui::layouts.app')

{{--
    The opening entry, posted (OpeningController@index; mockups/books-0.6, opening-posted).
      entry          App\Models\LedgerEntry, with lines
      state          OpeningBalances::state(): correctable, refusal
      closedThrough  the lock date, or null
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $date = Dates::plain($entry->entry_date);
    $postedOn = Clock::local($entry->posted_at)->format('Y-m-d');
    $lines = $entry->lines->map(static fn ($line): array => [
        'code' => (string) $line->account?->code,
        'account' => (string) $line->account?->name,
        'contact' => $line->contact?->name,
        'debit' => $line->amount()->isPositive() ? $line->amount() : Money::zero(),
        'credit' => $line->amount()->isNegative() ? $line->amount()->abs() : Money::zero(),
    ])->all();
    $total = Money::sum(array_column($lines, 'debit'));
@endphp

@section('title', 'Opening balances')
@section('heading', 'Accounts')

@section('content')
    <p class="page-lead">The <span class="term">opening entry</span> carries every balance from before your books start: one entry, dated on your start date.</p>
    @include('books.accounts.tabs', ['current' => 'opening'])
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        <section class="panel" aria-labelledby="ob-posted">
            <div class="panel-heading"><div><p class="eyebrow">Posted <time datetime="{{ $postedOn }}">{{ Figures::words($postedOn) }}</time></p><h2 id="ob-posted"><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a>: {{ $entry->memo }}</h2></div><span class="chip ok">Posted</span></div>
            <dl class="entry-facts"><div><dt>Start date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div><div><dt>Debits and credits</dt><dd>{{ $total->plain() }} each</dd></div></dl>
            @include('books.journal.lines-table', ['caption' => 'The lines of '.$entry->number])
        </section>
        <section class="panel" aria-labelledby="ob-correct">
            <div class="panel-heading"><div><p class="eyebrow">Correcting it</p><h2 id="ob-correct">Changes to the opening entry</h2></div></div>
            @if ($state['correctable'])
                <p>While <time datetime="{{ $date }}">{{ Figures::words($date) }}</time> is in open books, the opening entry can be corrected: it is reversed, and the corrected one is entered in its place. Once the books are closed through it, it is corrected with ordinary journal entries.</p>
                @can('post-entries')<div class="cluster"><a class="button secondary" href="{{ route('opening.form') }}">Correct the opening balances</a></div>@endcan
            @else
                <p><time datetime="{{ $date }}">{{ Figures::words($date) }}</time> is in closed books (closed through <time datetime="{{ $closedThrough }}">{{ Figures::words((string) $closedThrough) }}</time>), so the opening entry can't be reversed now. Correct an opening balance with an ordinary journal entry, dated in open books.</p>
                @can('post-entries')<div class="cluster"><a class="button secondary" href="{{ route('journal.create') }}">New journal entry</a></div>@endcan
            @endif
        </section>
    </div>
@endsection
