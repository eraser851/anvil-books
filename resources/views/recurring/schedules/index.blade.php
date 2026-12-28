@extends('anvil-ui::layouts.app')

{{--
    The schedules (SchedulesController@index; mockups/books-0.12, schedules), by name.
      kind     the kind asked for, or nothing
      retired  whether the retired ones are shown
      rows     list of schedule, next (date or null), amount (cents or null)
      due      how many dates are due
--}}

@use('Anvil\Core\Clock')
@use('App\Http\Books\Figures')
@use('App\Http\Recurring\ScheduleWords')
@use('App\Http\Sales\Settling')

@section('title', 'Schedules')
@section('heading', 'Recurring')
@section('actions')
    @canany(array_values(ScheduleWords::GATES))<a class="button secondary" href="{{ route('recurring.schedules.new') }}">New schedule</a>@endcanany
@endsection

@section('content')
    <p class="page-lead">A schedule reminds you and fills in the form. Nothing is recorded, issued or posted until you do it.</p>
    @include('recurring.partials.tabs', ['current' => 'recurring.schedules', 'due' => $due])
    <div class="stack-lg">
        <form class="report-controls panel-inset" method="get" action="{{ route('recurring.schedules') }}" aria-label="Which schedules" novalidate>
            <div class="field"><label for="s-kind">Kind</label><select id="s-kind" name="kind">
                <option value="">Every kind</option>
                @foreach (ScheduleWords::KINDS as $value => $label)
                    <option value="{{ $value }}" @selected($value === $kind)>{{ $label }}</option>
                @endforeach
            </select></div>
            <label class="choice"><input type="checkbox" name="retired" value="1" @checked($retired)> Show retired schedules</label>
            <button type="submit" class="button secondary">Show</button>
        </form>
        <section class="panel" aria-labelledby="s-list">
            <div class="panel-heading"><div><p class="eyebrow">{{ $retired ? 'Retired schedules shown' : 'Retired schedules hidden' }}</p><h2 id="s-list">{{ Figures::count(count($rows), 'schedule', 'schedules') }}</h2></div></div>
            @if ($rows === [])
                <p>No schedule matches. Choose another kind, or show the retired ones.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Every schedule, by name</caption>
                    <thead><tr><th scope="col">Schedule</th><th scope="col">Kind</th><th scope="col">With</th><th scope="col">How often</th><th scope="col">Next date</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($rows as ['schedule' => $schedule, 'next' => $next, 'amount' => $amount])
                            <tr>
                                <td class="lead"><a class="entry-no" href="{{ route('recurring.schedules.show', $schedule) }}">{{ $schedule->name }}</a></td>
                                <td data-label="Kind">{{ ScheduleWords::KINDS[$schedule->kind] }}</td>
                                <td data-label="With">{{ $schedule->contact?->name }}</td>
                                <td data-label="How often">{{ ScheduleWords::howOften($schedule) }}</td>
                                <td data-label="Next date">@if ($schedule->retired_at !== null)@php($since = Clock::local($schedule->retired_at)->format('Y-m-d'))<span class="muted-cell">Retired <time datetime="{{ $since }}">{{ Figures::short($since) }}</time></span>@elseif ($next === null)<span class="muted-cell">No more dates</span>@else<time datetime="{{ $next }}">{{ Figures::short($next) }}</time>@endif</td>
                                <td class="num main-amount" data-label="Amount">@if ($amount === null)<span class="muted-cell">Asked for</span>@else{{ Settling::plain($amount) }}@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <p class="sign-rule">A <span class="term">schedule</span> is a setting, not a record: it can be changed or retired at any time, and what it already made stays as it is.</p>
        </section>
    </div>
@endsection
