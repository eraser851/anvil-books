@extends('anvil-ui::layouts.app')

{{--
    A schedule's form (SchedulesController; mockups/books-0.12: schedule-bill, schedule-expense,
    schedule-invoice, schedule-journal, schedule-draw, schedule-change, phone-schedule-bill): its
    name and when it comes, then what it fills in, drawn as that document's own form draws it.
      form              App\Http\Recurring\ScheduleForm
      schedule          the schedule being changed, or null for a new one
      problems          App\Http\Books\Problems
      changedElsewhere  the schedule was changed in another tab: nothing sent was saved
      from              label, url: the document "Repeat this" filled it from, or null
      ahead             the first dates of a new one, or the dates of this one not answered yet
      lastOf            the last date when it comes a number of times, or null
      due               the dates of this one that are due already
      lines             what the document's part is drawn with
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Recurring\ScheduleWords')
@use('App\Models\Schedule')
@use('App\Recurring\ScheduleForms')
@use('App\Support\BooksIcons')

@php
    $noun = ScheduleWords::noun($form->kind);
    $title = $schedule === null ? "New {$noun} schedule" : 'Change the schedule';
    $save = $schedule === null ? 'Save the schedule' : 'Save the change';
    $one = $form->every === '1';
    $cancel = match (true) {
        $schedule !== null => route('recurring.schedules.show', $schedule),
        $from !== null => $from['url'],
        default => route('recurring.schedules.new'),
    };
@endphp

@section('title', $title)
@section('eyebrow', $schedule === null ? 'Recurring' : $schedule->name)
@section('heading', $title)

@section('content')
    <p class="page-lead">A schedule reminds you and fills in the form. Nothing is recorded, issued or posted until you do it.</p>
    <div class="stack-lg">
        @if ($changedElsewhere)
            <div class="notice warning" role="alert"><strong>This schedule was changed in another tab or window.</strong> Nothing you sent was saved. Here it is as it is now; make your change again.</div>
        @endif

        @include('books.partials.problems', ['title' => $schedule === null ? 'The schedule wasn\'t saved.' : 'The change wasn\'t saved.'])

        @if ($from !== null)
            <div class="notice info" role="status"><strong>Filled from <a class="entry-no" href="{{ $from['url'] }}">{{ $from['label'] }}</a>.</strong> Say how often it {{ $form->kind === Schedule::KIND_INVOICE ? 'repeats' : 'comes' }} and from when, and check what is filled in.</div>
        @endif

        @if ($schedule !== null)
            <div class="notice info" role="status"><strong>A change reaches every date not answered yet.</strong>
                @if ($due !== [])
                    {{ ScheduleWords::countWord(count($due)) }} {{ count($due) === 1 ? 'is' : 'are' }} already due: @foreach ($due as $day)<time datetime="{{ $day }}">{{ Figures::words($day) }}</time>{{ match (true) { $loop->last => '.', $loop->remaining === 1 => ' and', default => ',' } }} @endforeach {{ count($due) === 1 ? 'It' : 'They' }} will be filled in as you save it here, and so will every date after {{ count($due) === 1 ? 'it' : 'them' }}.
                @else
                    Each will be filled in as you save it here.
                @endif
                What was already made or skipped stays as it is.</div>
        @endif

        <form method="post" action="{{ $schedule === null ? route('recurring.schedules.store', $form->kind) : route('recurring.schedules.update', $schedule) }}" class="panel" novalidate aria-label="{{ $title }}">
            @csrf
            {{-- Enter in a field works the dates and the totals out: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            @if ($schedule === null)
                <input type="hidden" name="form_key" value="{{ $form->key }}">
                @if ($from !== null)<input type="hidden" name="from" value="{{ $form->from }}">@endif
            @else
                <input type="hidden" name="version" value="{{ $form->version ?? $schedule->version }}">
            @endif

            <div class="doc-head">
                <div class="field span-2"><label for="s-name">Name</label><input id="s-name" name="name" autocomplete="off" maxlength="{{ ScheduleForms::NAME_LIMIT }}" value="{{ $form->name }}" {!! $problems->attributesWithHelp('s-name') !!}><p class="help" id="s-name-help">What it is called in the list of what is due.</p>@include('books.partials.field-error', ['id' => 's-name'])</div>
            </div>

            <h2 class="field-label">When</h2>
            <div class="doc-head">
                <div class="field"><label for="s-every">Every</label><input id="s-every" name="every" inputmode="numeric" autocomplete="off" value="{{ $form->every }}" {!! $problems->attributes('s-every') !!}>@include('books.partials.field-error', ['id' => 's-every'])</div>
                <div class="field"><label for="s-unit">Weeks or months</label><select id="s-unit" name="unit">
                    <option value="week" @selected($form->unit === Schedule::UNIT_WEEK)>{{ $one ? 'Week' : 'Weeks' }}</option>
                    <option value="month" @selected($form->unit !== Schedule::UNIT_WEEK)>{{ $one ? 'Month' : 'Months' }}</option>
                </select></div>
                <div class="field"><label for="s-first">First date</label><input type="date" id="s-first" name="first_date" value="{{ $form->first }}" {!! $problems->attributes('s-first') !!}>@include('books.partials.field-error', ['id' => 's-first'])</div>
                <div class="field"><label for="s-last">Last date</label><input type="date" id="s-last" name="last_date" value="{{ $form->last }}" {!! $problems->attributes('s-last') !!}>@include('books.partials.field-error', ['id' => 's-last'])</div>
                <div class="field"><label for="s-times">Number of times</label><input id="s-times" name="times" inputmode="numeric" autocomplete="off" value="{{ $form->times }}" {!! $problems->attributes('s-times') !!}>@include('books.partials.field-error', ['id' => 's-times'])</div>
            </div>
            <p class="help">Give a last date or a number of times, not both. Leave both empty to go on until you retire the schedule.</p>
            @if ($ahead !== [])
                <p class="lock-line">{{ BooksIcons::svg('recurring') }}<span>{{ $schedule === null ? 'The first dates' : 'Dates not answered yet' }}: @foreach ($ahead as $day)<time datetime="{{ $day }}">{{ Figures::words($day) }}</time>{{ $loop->last ? '.' : ';' }} @endforeach @if ($lastOf !== null) The last of {{ $form->times }}: <time datetime="{{ $lastOf }}">{{ Figures::words($lastOf) }}</time>.@endif @if ($form->unit === Schedule::UNIT_MONTH && (int) substr($form->first, 8, 2) > 28) A shorter month takes its last day.@endif</span></p>
            @endif
            <div class="lines-actions"><button type="submit" class="button secondary small" name="action" value="dates">Update dates</button></div>

            <h2 class="field-label">What to fill in</h2>
            @include('recurring.schedules.fills.'.$form->kind, ['form' => $form->document, 'save' => $save] + $lines)

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="save">{{ $save }}</button>
                <a class="button secondary" href="{{ $cancel }}">Cancel</a>
            </div>
            <p class="help">{{ $schedule === null ? 'Saving records nothing in the books. A schedule can be changed or retired at any time.' : 'The schedule\'s page keeps a line that says what was changed, when and by whom.' }}</p>
        </form>
    </div>
@endsection
