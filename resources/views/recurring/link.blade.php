@extends('anvil-ui::layouts.app')

{{--
    "This is the one" (DueController@linkForm; mockups/books-0.12, this-is-the-one): the date due
    beside an expense recorded already, and what linking them does.
      schedule, date, attempt  the date due
      expense                  App\Models\Expense
      amount                   what the schedule says, in cents
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = $expense->label();
    $spent = Dates::plain((string) $expense->expense_date);
@endphp

@section('title', "Is {$name} the one?")
@section('eyebrow', 'Recurring')
@section('heading', "Is {$name} the one?")

@section('content')
    <div class="stack-lg">
        <section class="panel" aria-labelledby="one-both">
            <div class="panel-heading"><div><h2 id="one-both">Side by side</h2></div></div>
            <table class="amount-table rtable">
                <caption class="visually-hidden">The date due beside the expense</caption>
                <thead><tr><th scope="col"><span class="visually-hidden">What is compared</span></th><th scope="col">The date due</th><th scope="col">The expense</th></tr></thead>
                <tbody>
                    <tr><td class="lead">Name</td><td data-label="Date due"><a class="entry-no" href="{{ route('recurring.schedules.show', $schedule) }}">{{ $schedule->name }}</a></td><td data-label="{{ $name }}"><a class="entry-no" href="{{ route('expenses.show', $expense) }}">{{ $name }}</a></td></tr>
                    <tr><td class="lead">Date</td><td data-label="Date due"><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></td><td data-label="{{ $name }}"><time datetime="{{ $spent }}">{{ Figures::words($spent) }}</time></td></tr>
                    <tr><td class="lead">Vendor</td><td data-label="Date due">{{ $schedule->contact->name }}</td><td data-label="{{ $name }}">{{ $expense->contact->name }}</td></tr>
                    <tr><td class="lead">Amount</td><td data-label="Date due">{{ Settling::words($amount) }}</td><td data-label="{{ $name }}">{{ Settling::words($expense->amount_minor) }}</td></tr>
                    <tr><td class="lead">Paid from</td><td data-label="Date due">{{ $schedule->account === null ? 'A bill: paid later' : ExpenseWords::account($schedule->account) }}</td><td data-label="{{ $name }}">{{ ExpenseWords::account($expense->account) }}</td></tr>
                </tbody>
            </table>
        </section>
        <section class="panel" aria-labelledby="cf-what">
            <h2 id="cf-what" class="visually-hidden">What it does</h2>
            <ul class="defs">
                <li>{{ Figures::words($date) }} is then answered by {{ $name }}, and nothing more is made for it.</li>
                <li>Nothing posts: {{ $name }} is in the books already, and it does not change.</li>
                <li>{{ $name }} is not offered for any other date.</li>
                <li><strong>This can't be taken back. The date is due again only if the expense is voided.</strong></li>
            </ul>
            <form method="post" action="{{ route('recurring.link.store', [$schedule, $date, $attempt, $expense]) }}" aria-label="Is {{ $name }} the one?" novalidate>
                @csrf
                <div class="cluster form-actions"><button type="submit" class="button primary">This is the one</button><a class="button secondary" href="{{ route('recurring') }}">Back to what is due</a></div>
            </form>
        </section>
    </div>
@endsection
