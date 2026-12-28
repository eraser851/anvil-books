@extends('anvil-ui::layouts.app')

{{--
    Recurring before the first schedule (mockups/books-0.12, recurring-empty), under either tab.
      tab  the route name of the tab
--}}

@use('App\Http\Recurring\ScheduleWords')
@use('App\Support\BooksIcons')

@section('title', 'Recurring')
@section('heading', 'Recurring')

@section('content')
    <p class="page-lead">A schedule reminds you and fills in the form. Nothing is recorded, issued or posted until you do it.</p>
    @include('recurring.partials.tabs', ['current' => $tab, 'due' => 0])
    <div class="stack-lg">
        <section class="panel empty-state" aria-label="No schedules yet">
            {{ BooksIcons::svg('recurring') }}
            <p><strong>No schedules yet</strong></p>
            <p>Rent, hosting, a customer you bill every month: set one up once, and it is listed here on each date it is due. The quickest way is to open one you recorded before and choose "Repeat this".</p>
            <div class="cluster"><a class="button primary" href="{{ route('expenses.bills') }}">Open the bills</a><a class="button secondary" href="{{ route('expenses') }}">Open the expenses</a></div>
        </section>
        @canany(array_values(ScheduleWords::GATES))
            @include('recurring.partials.kinds', ['title' => 'Or start from an empty form'])
        @endcanany
    </div>
@endsection
