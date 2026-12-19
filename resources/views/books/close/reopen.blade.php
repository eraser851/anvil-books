@extends('anvil-ui::layouts.app')

{{--
    Reopen the books (CloseController; mockups/books-0.6, reopen and reopen-no-reason).
      closedThrough  the lock date
      closedYear     the fiscal year the lock date ends, or null
      choices        earlier month ends, newest first
      chosen         the date chosen ("nothing": nothing stays closed)
      reason         the reason as typed
      problems       App\Http\Books\Problems
--}}

@use('App\Http\Books\Figures')

@section('title', 'Reopen the books')
@section('eyebrow', 'Close the books')
@section('heading', 'Reopen the books')

@section('content')
    <p class="page-lead">Reopening lowers the lock date so entries dated after it can be posted again. It needs a reason, and it is kept in the list of closes. Nothing already posted changes.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The books weren\'t reopened.'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => $closedYear !== null ? "The year {$closedYear} is closed." : null])
        <form method="post" action="{{ route('close.reopen.store') }}" class="panel" novalidate aria-label="Reopen the books">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="ro-to">Reopen to</label><select id="ro-to" name="through" data-reopen-to aria-describedby="ro-to-help{{ $problems->field('ro-to') !== null ? ' ro-to-error' : '' }}" @if ($problems->field('ro-to') !== null) aria-invalid="true" @endif>
                    @foreach ($choices as $date)
                        <option value="{{ $date }}" @selected($chosen === $date)>{{ Figures::words($date) }}</option>
                    @endforeach
                    <option value="nothing" @selected($chosen === 'nothing')>Nothing closed</option>
                </select><p class="help" id="ro-to-help">The books stay closed through this date.</p>@include('books.partials.field-error', ['id' => 'ro-to'])</div>
                <div class="field span-all"><label for="ro-reason">Reason</label><textarea id="ro-reason" name="reason" rows="3" maxlength="500" aria-describedby="{{ $problems->field('ro-reason') !== null ? 'ro-reason-error' : 'ro-reason-help' }}" @if ($problems->field('ro-reason') !== null) aria-invalid="true" @endif>{{ $reason }}</textarea>@if ($problems->field('ro-reason') === null)<p class="help" id="ro-reason-help">Kept with the change, for you and your accountant.</p>@endif @include('books.partials.field-error', ['id' => 'ro-reason'])</div>
            </div>
            <p class="card-foot">Every date after the one you choose opens again. Retained earnings in later years follow by themselves; close again when the change is posted.</p>
            <div class="cluster form-actions"><button type="submit" class="button primary" data-reopen-button>{{ $chosen === 'nothing' ? 'Reopen every date' : 'Reopen to '.Figures::words($chosen) }}</button><a class="button secondary" href="{{ route('close') }}">Cancel</a></div>
        </form>
    </div>
@endsection
