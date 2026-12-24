@extends('anvil-ui::layouts.app')

{{--
    Close the books (CloseController@index; mockups/books-0.6, close).
      closedThrough  the lock date, or null
      since          the date of the newest change
      history        every App\Models\LockChange, newest first
      monthEnds, yearToClose  for the close form
      startMonth     the fiscal year's first month
      thisYear       the fiscal year of today
      closedYear     the year the lock date ends, or null
      reconciled, before  for books.close.bank
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Models\LockChange')

@php
    $months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $span = $months[$startMonth - 1].' to '.$months[($startMonth + 10) % 12];
    $state = $closedYear !== null ? $closedYear.' closed; '.($closedYear + 1).' open' : $thisYear.' open';
@endphp

@section('title', 'Close the books')
@section('heading', 'Close the books')

@section('content')
    <p class="page-lead">Closing sets the <span class="term">lock date</span>: nothing dated on or before it can be posted or reversed into. An old mistake is corrected by an entry dated after it.</p>
    <div class="stack-lg">
        @include('books.close.notices')
        <div class="stat-strip" role="list">
            <div role="listitem"><p>{{ Icon::svg('lock') }}Closed through</p><strong class="word">@if ($closedThrough !== null)<time datetime="{{ $closedThrough }}">{{ Figures::words($closedThrough) }}</time>@else Nothing closed @endif</strong>@if ($since !== null)<span class="stat-note">Since <time datetime="{{ $since }}">{{ Figures::short($since) }}</time></span>@endif</div>
            <div role="listitem"><p>{{ Icon::svg('reports') }}Fiscal year</p><strong class="word">{{ $span }}</strong><span class="stat-note">{{ $state }}</span></div>
        </div>
        @can('close-books')
            <div class="grid-2">
                @include('books.close.month-form', ['id' => 'close-through'])
                <section class="panel" aria-labelledby="reopen-box">
                    <div class="panel-heading"><div><p class="eyebrow">Reopening</p><h2 id="reopen-box">Reopen the books</h2></div></div>
                    @if ($closedThrough !== null)
                        <p>Lowers the lock date, with a reason. Nothing in the ledger changes, and the change is kept below.</p><div class="cluster form-actions"><a class="button secondary" href="{{ route('close.reopen') }}">Reopen</a></div>
                    @else
                        <p>Nothing is closed, so there is nothing to reopen.</p>
                    @endif
                </section>
            </div>
        @endcan
        @include('books.close.bank')
        <section class="panel" aria-labelledby="closes">
            <div class="panel-heading"><div><p class="eyebrow">History</p><h2 id="closes">Every close and reopen</h2></div></div>
            <table class="amount-table rtable">
                <caption class="visually-hidden">Every close and reopen</caption>
                <thead><tr><th scope="col">When</th><th scope="col">What</th><th scope="col">Closed through</th><th scope="col">Reason</th></tr></thead>
                <tbody>
                    @foreach ($history as $change)
                        @php($when = Clock::local($change->changed_at)->format('Y-m-d'))
                        <tr>
                            <td class="lead"><time datetime="{{ $when }}">{{ Figures::short($when) }}</time></td>
                            <td data-label="What">{{ match ($change->kind) { LockChange::YEAR_CLOSE => 'Year closed '.$change->fiscal_year.', after the checklist', LockChange::REOPEN => $change->fiscal_year !== null ? 'Reopened '.$change->fiscal_year : 'Reopened', default => 'Closed' } }}</td>
                            <td data-label="Closed through">@if ($change->closed_through !== null)<time datetime="{{ $change->closed_through }}">{{ Figures::short($change->closed_through) }}</time>@else Nothing closed @endif</td>
                            <td class="full" data-label="Reason">{{ $change->reason }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    </div>
@endsection
