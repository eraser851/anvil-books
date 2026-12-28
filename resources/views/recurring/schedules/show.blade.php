@extends('anvil-ui::layouts.app')

{{--
    A schedule's page (SchedulesController@show; mockups/books-0.12: schedule-rent, schedule-reversed,
    schedule-retired): what it fills in and when, its next dates, each date so far with its answer,
    and what was changed.
      schedule  App\Models\Schedule, with lines, contact, account
      amount    in cents, or null when it is asked for
      dueNow    the dates due by today with no answer
      next      the next dates after today
      past      App\Http\Recurring\PastRows::of()
      history   its changes, newest first
      names     who did them, by id
      chart     every account, by id
      contacts  every contact, by id
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\History\Action')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Recurring\ScheduleWords')
@use('App\Http\Sales\Settling')
@use('App\Invoicing\InvoiceArithmetic')
@use('App\Ledger\Dates')
@use('App\Models\Schedule')
@use('App\Models\ScheduleOccurrence')
@use('App\Recurring\PastAnswer')

@php
    $kind = $schedule->kind;
    $first = Dates::plain((string) $schedule->first_date);
    $setUp = Clock::local($schedule->created_at)->format('Y-m-d');
    $retiredOn = $schedule->retired_at === null ? null : Clock::local($schedule->retired_at)->format('Y-m-d');
    $answerWords = [ScheduleOccurrence::MADE => ['Made', 'chip ok'], ScheduleOccurrence::LINKED => ['Linked', 'chip accent'], ScheduleOccurrence::SKIPPED => ['Skipped', 'chip']];
    $asked = '<span class="muted-cell">Asked for</span>';
@endphp

@section('title', $schedule->name)
@section('eyebrow', 'Schedule')
@section('heading', $schedule->name)
@section('actions')
    <div class="chips">@if ($retiredOn !== null)<span class="chip warn">Retired <time datetime="{{ $retiredOn }}">{{ Figures::short($retiredOn) }}</time></span>@else<span class="chip ok">{{ ScheduleWords::every($schedule->every, $schedule->unit) }}</span>@endif</div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('recurring.partials.news', ['news' => session('schedule')])

        <section class="panel" aria-labelledby="facts-s">
            <h2 id="facts-s" class="visually-hidden">About {{ $schedule->name }}</h2>
            <dl class="entry-facts">
                <div><dt>Fills in</dt><dd>{{ ScheduleWords::KINDS[$kind] }}</dd></div>
                @if ($schedule->contact !== null)<div><dt>{{ ScheduleWords::who($kind) }}</dt><dd><a href="{{ route($kind === Schedule::KIND_INVOICE ? 'sales.customer' : 'expenses.vendors.show', $schedule->contact) }}">{{ $schedule->contact->name }}</a></dd></div>@endif
                @if ($schedule->account !== null)<div><dt>Paid from</dt><dd>{{ ExpenseWords::account($schedule->account) }}</dd></div>@endif
                @if ($schedule->method !== null)<div><dt>Method</dt><dd>{{ ExpenseWords::method($schedule->method, null) }}</dd></div>@endif
                <div><dt>How often</dt><dd>{{ ScheduleWords::every($schedule->every, $schedule->unit) }} from <time datetime="{{ $first }}">{{ Figures::words($first) }}</time>@if ($schedule->times !== null), {{ Figures::count($schedule->times, 'time', 'times') }}@elseif ($schedule->last_date !== null) until <time datetime="{{ Dates::plain((string) $schedule->last_date) }}">{{ Figures::words(Dates::plain((string) $schedule->last_date)) }}</time>@endif</dd></div>
                @if ($schedule->memo !== null)<div><dt>Memo</dt><dd>{{ $schedule->memo }}</dd></div>@endif
                <div><dt>Set up</dt><dd><time datetime="{{ $setUp }}">{{ Figures::words($setUp) }}</time>@if (isset($names[$schedule->created_by])) by {{ $names[$schedule->created_by] }}@endif</dd></div>
            </dl>
            @if ($kind === Schedule::KIND_JOURNAL)
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The lines it fills in</caption>
                    <thead><tr><th scope="col">Account</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th></tr></thead>
                    <tbody>
                        @foreach ($schedule->lines as $line)
                            <tr><td class="lead"><span class="code">{{ $line->account->code }}</span> {{ $line->account->name }}@if ($line->contact_id !== null) <span class="doc-ref">{{ $contacts->get($line->contact_id)?->name }}</span>@endif @if ($line->memo !== null) <span class="doc-ref">{{ $line->memo }}</span>@endif</td><td class="num" data-label="Debit">@if ($line->amount_minor === null){!! $asked !!}@elseif ($line->amount_minor > 0){{ Settling::plain($line->amount_minor) }}@endif</td><td class="num" data-label="Credit">@if ($line->amount_minor < 0){{ Settling::plain(-$line->amount_minor) }}@endif</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @elseif ($kind === Schedule::KIND_INVOICE)
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The lines of each invoice it fills in</caption>
                    <thead><tr><th scope="col">Description</th><th scope="col">Account</th><th scope="col" class="num">Quantity</th><th scope="col" class="num">Unit price</th></tr></thead>
                    <tbody>
                        @foreach ($schedule->lines as $line)
                            <tr><td class="lead">{{ $line->description }}@if ($line->taxable) <span class="chip">Taxable</span>@endif</td><td data-label="Account"><span class="code">{{ $line->account->code }}</span> {{ $line->account->name }}</td><td class="num" data-label="Quantity">@if ($line->quantity === null){!! $asked !!}@else{{ InvoiceArithmetic::quantityText($line->quantity) }}@endif</td><td class="num main-amount" data-label="Unit price">@if ($line->unit_price_minor === null){!! $asked !!}@else{{ Settling::plain($line->unit_price_minor) }}@endif</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full">Total before sales tax</td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Amount">@if ($amount === null){!! $asked !!}@else{{ Settling::plain($amount) }}@endif</td></tr></tfoot>
                </table>
            @else
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The lines of each document it fills in</caption>
                    <thead><tr><th scope="col">Account</th><th scope="col">Line memo</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($schedule->lines as $line)
                            @php
                                $lineKind = ExpenseWords::lineKind($line->account);
                            @endphp
                            <tr><td class="lead"><span class="code">{{ $line->account->code }}</span> {{ $line->account->name }}@if ($lineKind !== null)@include('expenses.partials.line-kind', ['words' => $lineKind])@endif</td><td class="full" data-label="Line memo">{{ $line->memo }}</td><td class="num main-amount" data-label="Amount">@if ($line->amount_minor === null){!! $asked !!}@else{{ Settling::plain($line->amount_minor) }}@endif</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full">Total</td><td class="hide-phone"></td><td class="num main-amount" data-label="Amount">@if ($amount === null){!! $asked !!}@else{{ Settling::plain($amount) }}@endif</td></tr></tfoot>
                </table>
            @endif
        </section>

        @if ($retiredOn === null)
            <section class="panel" aria-labelledby="next-s">
                <div class="panel-heading"><div><h2 id="next-s">Next dates</h2></div></div>
                @if ($dueNow !== [])
                    <p>Due now: @foreach ($dueNow as $day)<time datetime="{{ $day }}">{{ Figures::words($day) }}</time>{{ $loop->last ? '.' : '; ' }}@endforeach <a href="{{ route('recurring') }}">See what is due</a></p>
                @endif
                @if ($next === [])
                    <p>There is no date after today.</p>
                @else
                    <p>@foreach ($next as $day)<time datetime="{{ $day }}">{{ Figures::words($day) }}</time>{{ $loop->last ? '.' : '; ' }}@endforeach</p>
                    <p class="card-foot muted small">Each is listed under Due from its own day on.</p>
                @endif
            </section>
        @endif

        <section class="panel" aria-labelledby="past-s">
            <div class="panel-heading"><div><h2 id="past-s">Past dates</h2></div></div>
            @if ($past === [])
                <p>No date has been answered yet.</p>
            @else
                <table class="amount-table rtable due-table">
                    <caption class="visually-hidden">Each date so far and how it was answered</caption>
                    <thead><tr><th scope="col">Date due</th><th scope="col">Answer</th><th scope="col">With</th><th scope="col">Answered on</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($past as $row)
                            @php
                                $answer = $row['answer'];
                                $given = $answer->occurrence->answer;
                                $linked = $given === ScheduleOccurrence::LINKED;
                                $dueAgain = $retiredOn === null || $row['again'] || ! $loop->last ? 'The date was due again.' : '';
                            @endphp
                            <tr @if (! $answer->stands()) class="is-void" @endif>
                                <td class="lead"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td>
                                <td data-label="Answer"><span class="{{ $answerWords[$given][1] }}">{{ $answerWords[$given][0] }}</span></td>
                                <td class="full">
                                    @if ($given === ScheduleOccurrence::SKIPPED)
                                        {{ $answer->occurrence->reason === null ? 'No reason given' : 'Reason: '.$answer->occurrence->reason }}
                                    @elseif ($row['url'] !== null)
                                        <a class="entry-no" href="{{ $row['url'] }}">{{ $answer->label }}</a>
                                    @else
                                        {{ $answer->label }}
                                    @endif
                                    @if ($row['void'] !== null)
                                        <p class="line-kind">{{ Icon::svg('info') }}<span>Void since <time datetime="{{ $row['void']['date'] }}">{{ Figures::words($row['void']['date']) }}</time>@if ($row['void']['entry'] !== null), with <a class="entry-no" href="{{ route('journal.entry', $row['void']['entry']) }}">{{ $row['void']['entry']->number }}</a>@endif. {{ $dueAgain }}</span></p>
                                    @elseif ($answer->state === PastAnswer::DISCARDED)
                                        <p class="line-kind">{{ Icon::svg('info') }}<span>Discarded. {{ $dueAgain }}</span></p>
                                    @endif
                                    @if ($row['again'])
                                        <p class="line-kind">{{ Icon::svg('info') }}<span>{{ $answerWords[$given][0] }} {{ $answer->occurrence->attempt === 2 ? 'a second time' : 'again, the '.ScheduleWords::ordinal($answer->occurrence->attempt).' time' }}.</span></p>
                                    @endif
                                    @if ($row['dated'] !== null || $linked)
                                        <p class="line-kind">{{ Icon::svg($row['closed'] && ! $linked ? 'lock' : 'info') }}<span>@if ($row['dated'] !== null)Dated <time datetime="{{ $row['dated'] }}">{{ Figures::words($row['dated']) }}</time>{{ $row['closed'] && ! $linked ? ': its own date was in closed books.' : '.' }}@endif @if ($linked) It was recorded already: "This is the one".@endif</span></p>
                                    @endif
                                    @if ($row['reversedBy'] !== null)
                                        @php
                                            $reversedOn = Dates::plain((string) $row['reversedBy']->entry_date);
                                        @endphp
                                        <p class="line-kind">{{ Icon::svg('info') }}<span>Reversed by <a class="entry-no" href="{{ route('journal.entry', $row['reversedBy']) }}">{{ $row['reversedBy']->number }}</a> on <time datetime="{{ $reversedOn }}">{{ Figures::words($reversedOn) }}</time>. The date stays answered. If the cost still belongs here, post a new journal entry.</span></p>
                                    @endif
                                </td>
                                <td data-label="Answered on"><time datetime="{{ $row['on'] }}">{{ Figures::short($row['on']) }}</time></td>
                                <td class="num main-amount" data-label="Amount">{{ $row['amount'] === null ? '' : Settling::plain($row['amount']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <p class="sign-rule">An answer is final. A date is due again only when what it was made into, or linked to, is voided, or its draft is discarded.@if ($kind === Schedule::KIND_INVOICE) An invoice's amount is before sales tax.@endif</p>
        </section>

        <section class="panel" aria-labelledby="hist-s">
            <div class="panel-heading"><div><h2 id="hist-s">Changes</h2></div></div>
            <ul class="defs">
                @foreach ($history as $change)
                    @php
                        $changedOn = Clock::local($change->happened_at)->format('Y-m-d');
                        $by = isset($names[$change->user_id]) ? " by {$names[$change->user_id]}" : '';
                    @endphp
                    <li><strong><time datetime="{{ $changedOn }}">{{ Figures::words($changedOn) }}</time></strong>: @if ($change->action === Action::SCHEDULE_CREATED)set up{{ $by }}.@elseif ($change->action === Action::SCHEDULE_RETIRED)retired{{ $by }}.@else{{ "changed{$by}." }} {{ implode(' ', ScheduleWords::changes($change->old_values, $change->new_values, $chart, $contacts)) }}@endif</li>
                @endforeach
            </ul>
        </section>

        @can(ScheduleWords::GATES[$kind])
            @if ($retiredOn === null)
                <section class="panel" aria-labelledby="act-s">
                    <div class="panel-heading"><div><h2 id="act-s">Changing, retiring</h2></div></div>
                    <div class="doc-actions">
                        <div><div class="cluster"><a class="button secondary" href="{{ route('recurring.schedules.edit', $schedule) }}">Change</a></div><div class="action-words"><p>What it fills in, how often, or its end. What was already made stays as it is.</p></div></div>
                        <div><div class="cluster"><a class="button secondary" href="{{ route('recurring.schedules.retire', $schedule) }}">Retire</a></div><div class="action-words"><p>For something that has stopped. No more dates come due; this page and what it made stay.</p></div></div>
                    </div>
                </section>
            @endif
        @endcan
    </div>
@endsection
