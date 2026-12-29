@extends('anvil-ui::layouts.app')

{{--
    Sales › Estimates: the estimates, newest first (EstimatesController@index; mockups/books-0.13,
    estimates and estimates-month-end).
      rows     each estimate or draft: id, draft (1 for a draft), number, contact_id, date, good_until,
               total_minor (null: not worked out), has_lines, left_minor (null: no longer invoiced, or a
               draft), status (App\Estimates\EstimateState's value, or "draft"), replaced_by (an Estimate)
      people   contact id => name: everyone an estimate or a draft is for
      today    the date they are read on
      filters  status, contact, from, to
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Controllers\Sales\EstimatesController')
@use('App\Http\Sales\Settling')

@php
    $chips = ['draft' => 'chip', 'open' => 'chip accent', 'accepted' => 'chip ok', 'out of date' => 'chip warn'];
    $statuses = EstimatesController::statuses();
@endphp

@section('title', 'Estimates')
@section('heading', 'Sales')
@section('actions')
    @can('manage-sales')
        <a class="button primary" href="{{ route('sales.estimates.drafts.create') }}">New estimate</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">Estimates from the newest. An estimate is an offer: it is not in the books, and nothing is owed on it. What each one reads on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    @include('invoicing.partials.tabs', ['current' => 'sales.estimates'])
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif

        <form class="report-controls panel-inset" method="get" action="{{ route('sales.estimates') }}" aria-label="Which estimates">
            <div class="field"><label for="i-status">Status</label><select id="i-status" name="status">
                <option value="">Every status</option>
                @foreach ($statuses as $value => $label)
                    <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="field wide"><label for="i-for">For</label><select id="i-for" name="contact">
                <option value="">Everyone</option>
                @foreach ($people as $id => $name)
                    <option value="{{ $id }}" @selected((string) $id === $filters['contact'])>{{ $name }}</option>
                @endforeach
            </select></div>
            <div class="field"><label for="i-from">Dated from</label><input type="date" id="i-from" name="from" value="{{ $filters['from'] }}"></div>
            <div class="field"><label for="i-to">To</label><input type="date" id="i-to" name="to" value="{{ $filters['to'] }}"></div>
            <button type="submit" class="button secondary">Show</button>
        </form>

        <section class="panel" aria-labelledby="i-list">
            <div class="panel-heading"><div><h2 id="i-list">{{ Figures::count(count($rows), 'estimate', 'estimates') }}</h2></div></div>
            @if ($rows === [])
                <p>No estimate matches. Choose another status, person or dates.</p>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Estimates, newest first</caption>
                    <thead><tr><th scope="col">Number</th><th scope="col">For</th><th scope="col">Date</th><th scope="col">Good until</th><th scope="col" class="num">Total</th><th scope="col" class="num">Left, before tax</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php($name = $row['contact_id'] === null ? null : ($people[$row['contact_id']] ?? null))
                            <tr>
                                <td class="lead">
                                    @if ($row['draft'])
                                        @can('manage-sales')<a href="{{ route('sales.estimates.drafts.edit', $row['id']) }}">Draft<span class="visually-hidden">{{ $name === null ? ', for nobody yet' : ', '.$name }}</span></a>@else Draft @endcan
                                    @else
                                        <a class="entry-no" href="{{ route('sales.estimates.show', $row['id']) }}">{{ $row['number'] }}</a>
                                    @endif
                                </td>
                                <td data-label="For">@if ($name === null)<span class="muted-cell">Nobody chosen yet</span>@else<a href="{{ route('sales.customer', $row['contact_id']) }}">{{ $name }}</a>@endif</td>
                                <td data-label="Date">@if ($row['date'] !== null)<time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time>@else<span class="muted-cell">No date yet</span>@endif</td>
                                <td data-label="Good until">@if ($row['good_until'] !== null)<time datetime="{{ $row['good_until'] }}">{{ Figures::short($row['good_until']) }}</time>@else<span class="muted-cell">Not given</span>@endif</td>
                                <td class="num main-amount" data-label="Total">@if (! $row['has_lines'])<span class="muted-cell">No lines yet</span>@elseif ($row['total_minor'] === null)<span class="muted-cell">Not worked out</span>@else{{ Settling::plain($row['total_minor']) }}@endif</td>
                                <td class="num" data-label="Left, before tax">@if ($row['left_minor'] !== null){{ Settling::plain($row['left_minor']) }}@else<span class="muted-cell">{{ $row['draft'] ? 'Not issued' : 'None' }}</span>@endif</td>
                                <td class="full" data-label="Status"><span class="{{ $chips[$row['status']] ?? 'chip off' }}">{{ $statuses[$row['status']] }}</span>@if ($row['replaced_by'] !== null) <span class="doc-ref">by <a class="entry-no" href="{{ route('sales.estimates.show', $row['replaced_by']) }}">{{ $row['replaced_by']->number }}</a></span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <p class="sign-rule">One status each, the first that applies: replaced, the answer recorded last, out of date, open. An offer stands on its last day and is out of date from the next. "Left" is what is not on an invoice yet.</p>
        </section>
    </div>
@endsection
