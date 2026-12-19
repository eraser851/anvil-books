@extends('anvil-ui::layouts.app')

{{--
    The opening balances before there is an opening entry (OpeningController@index;
    mockups/books-0.6, opening-first).
      yearStart  the start of this fiscal year, the usual start date
--}}

@use('App\Http\Books\Figures')

@section('title', 'Opening balances')
@section('heading', 'Accounts')

@section('content')
    <p class="page-lead">The <span class="term">opening entry</span> carries every balance from before your books start: one entry, dated on your start date.</p>
    @include('books.accounts.tabs', ['current' => 'opening'])
    <div class="stack-lg">
        <section class="panel" aria-labelledby="ob-what">
            <div class="panel-heading"><div><p class="eyebrow">First, a start date</p><h2 id="ob-what">What a start date is</h2></div></div>
            <p>Your books' <strong>start date</strong> is the date of the opening entry. For most businesses it is the first day of a fiscal year (<time datetime="{{ $yearStart }}">{{ Figures::words($yearStart) }}</time> for this one); someone moving in partway through a year can pick any date. Nothing else can be dated before it.</p>
            <p>The opening entry holds each account's balance from your last balance sheet, spreadsheet or old system. It must balance like every entry. While the start date is in open books it can be reversed and entered again; once closed, it is corrected with ordinary journal entries.</p>
        </section>
        @can('post-entries')
            <div class="choice-cards">
                <div class="choice-card"><h3>Enter them on a form</h3><p>One line per account with a balance, in Debit or Credit, with the totals as you type.</p><a class="button primary" href="{{ route('opening.form') }}">Use the form</a></div>
                <div class="choice-card"><h3>Import a trial balance</h3><p>A CSV file with account code or name, debit, credit and, for receivables and payables, the contact. You see a preview before anything posts.</p><a class="button secondary" href="{{ route('opening.import') }}">Import a CSV file</a></div>
            </div>
        @endcan
    </div>
@endsection
