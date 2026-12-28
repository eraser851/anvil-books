@extends('anvil-ui::layouts.app')

{{--
    What is due (App\Http\Recurring\DuePage; mockups/books-0.12: due, due-may-be, due-repair,
    due-closed, refused-old-window, and phone-due): every date up to today with no answer yet.
      today          today's date
      lines          list of App\Recurring\DueLine
      closedThrough  the lock date when a line is offered another date for it, or null
      next           date, schedule: the first date to come while nothing is due; or null
      refused        title, sentences: why nothing was made, skipped or linked; or null
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Recurring\ScheduleWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Recurring\ScheduleDocuments')

@section('title', 'Recurring')
@section('heading', 'Recurring')
@section('actions')
    @canany(array_values(ScheduleWords::GATES))<a class="button secondary" href="{{ route('recurring.schedules.new') }}">New schedule</a>@endcanany
@endsection

@section('content')
    <p class="page-lead">A schedule reminds you and fills in the form. Nothing is recorded, issued or posted until you do it.</p>
    @include('recurring.partials.tabs', ['current' => 'recurring', 'due' => count($lines)])
    <div class="stack-lg">
        @include('recurring.partials.news', ['news' => session('due')])
        @if ($refused !== null)
            <div class="notice danger error-summary" role="alert"><strong>{{ $refused['title'] }}</strong> {{ implode(' ', $refused['sentences']) }}</div>
        @endif
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'A date due before then is offered with the first open date.'])

        @if ($lines === [])
            <section class="panel" aria-labelledby="due-list">
                <div class="panel-heading"><div><h2 id="due-list">Nothing is due</h2></div></div>
                @if ($next === null)
                    <p>No schedule has a date to come.</p>
                @else
                    <p>The next date is <time datetime="{{ $next['date'] }}">{{ Figures::words($next['date']) }}</time>: <a href="{{ route('recurring.schedules.show', $next['schedule']) }}">{{ $next['schedule']->name }}</a>. It is listed here from that day on.</p>
                @endif
            </section>
        @else
            <section class="panel" aria-labelledby="due-list">
                <div class="panel-heading"><div><h2 id="due-list">{{ Figures::count(count($lines), 'date', 'dates') }} due on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time></h2></div></div>
                <table class="amount-table rtable due-table">
                    <caption class="visually-hidden">What is due on {{ Figures::words($today) }}, the earliest first</caption>
                    <thead><tr><th scope="col">Due</th><th scope="col">What</th><th scope="col" class="num">Amount</th><th scope="col" class="c-do">What to do</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            @php
                                $schedule = $line->schedule;
                                $of = $schedule->name.', '.Figures::words($line->dueDate);
                                $at = [$schedule, $line->dueDate, $line->attempt];
                                $made = $line->mayBe === [] ? 'primary' : 'secondary';
                            @endphp
                            <tr>
                                <td data-label="Due"><time datetime="{{ $line->dueDate }}">{{ Figures::short($line->dueDate) }}</time></td>
                                <td class="lead"><a class="entry-no" href="{{ route('recurring.schedules.show', $schedule) }}">{{ $schedule->name }}</a> <span class="doc-ref">{{ ScheduleWords::KINDS[$schedule->kind] }}@if ($schedule->contact !== null), {{ $schedule->contact->name }}@endif</span>
                                    @if ($line->attempt > 1)
                                        <p class="line-kind">{{ Icon::svg('info') }}<span>Due for the {{ ScheduleWords::ordinal($line->attempt) }} time: what answered it before was voided or discarded.</span></p>
                                    @endif
                                    @foreach ($line->mayBe as $expense)
                                        @php
                                            $spent = Dates::plain((string) $expense->expense_date);
                                        @endphp
                                        <p class="line-kind">{{ Icon::svg('info') }}<span><a class="entry-no" href="{{ route('expenses.show', $expense) }}">{{ $expense->label() }}</a> of <time datetime="{{ $spent }}">{{ Figures::words($spent) }}</time> is for the same vendor and the same amount. If it is this one, making it would count the cost twice.</span></p>
                                    @endforeach
                                    @if ($line->toRepair !== [])
                                        <p class="line-kind">{{ Icon::svg('info') }}<span>{{ ScheduleWords::toRepair($line->toRepair, $schedule) }}</span></p>
                                    @endif
                                    @if ($line->dateMoved())
                                        <p class="line-kind">{{ Icon::svg('lock') }}<span>{{ Figures::words($line->dueDate) }} is in closed books. It is offered dated <time datetime="{{ $line->offeredDate }}">{{ Figures::words($line->offeredDate) }}</time>, the first open date.</span></p>
                                    @endif
                                </td>
                                <td class="num main-amount" data-label="Amount">@if ($line->amount === null)<span class="muted-cell">Asked for</span>@else{{ Settling::plain($line->amount->minor()) }}@endif</td>
                                <td class="full">
                                    @can(ScheduleWords::GATES[$schedule->kind])
                                        <div class="cluster">
                                            @foreach ($line->mayBe as $expense)
                                                <a class="button primary small" href="{{ route('recurring.link', [...$at, $expense]) }}">This is the one<span class="visually-hidden">: {{ $expense->label() }}, for {{ $of }}</span></a>
                                            @endforeach
                                            @if ($line->toRepair !== [])
                                                <a class="button primary small" href="{{ route('recurring.schedules.edit', $schedule) }}">Change the schedule<span class="visually-hidden">: {{ $schedule->name }}</span></a>
                                            @elseif (ScheduleDocuments::isDraft($schedule->kind))
                                                <form method="post" action="{{ route('recurring.make.store', $at) }}">@csrf<button type="submit" class="button {{ $made }} small">Make it<span class="visually-hidden">: {{ $of }}</span></button></form>
                                            @else
                                                <a class="button {{ $made }} small" href="{{ route('recurring.make', $at) }}">Make it<span class="visually-hidden">: {{ $of }}</span></a>
                                            @endif
                                            <a class="button secondary small" href="{{ route('recurring.skip', $at) }}">Skip<span class="visually-hidden">: {{ $of }}</span></a>
                                        </div>
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="sign-rule">Every date up to today with no answer yet, the earliest first. A date you miss stays here, each on its own line.</p>
            </section>
            <section class="panel" aria-labelledby="due-ways">
                <div class="panel-heading"><div><h2 id="due-ways">Two answers</h2></div></div>
                <ul class="defs">
                    <li><strong>Make it</strong> opens the bill or expense form filled from the schedule, or an invoice or journal draft. You look it over, then record, issue or post it.</li>
                    <li><strong>Skip</strong> is for a date with nothing to record. A skip is final: the date is never offered again.</li>
                </ul>
            </section>
        @endif
    </div>
@endsection
