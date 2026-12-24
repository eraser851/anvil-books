@extends('anvil-ui::layouts.app')

{{--
    "Undo the statement of August 31, 2027?" (FinishedStatementsController@undoForm and @undo; mockups/books-0.9: reconcile-undo
    and reconcile-undo-refused): what it does and the reason, answered here; or why it can't be done now.
      statement   App\Models\Reconciliation; end: its end date
      account     App\Models\LedgerAccount; start: its App\Models\BankStart
      before      the day the account is then reconciled through, or null
      reason      as typed
      stays       App\Banking\Reconciliations::undoRefusalsOn() (empty when it can be undone)
      names       people's names by id
      statements, latest   App\Banking\StatementReading
      problems    App\Http\Books\Problems
--}}

@use('Anvil\Core\Clock')
@use('App\Banking\Reconciliations')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $name = BankPages::account($account);
    $on = Clock::local($statement->finished_at)->format('Y-m-d');
    $title = 'Undo the statement of '.Figures::words($end).'?';
@endphp

@section('title', $title)
@section('eyebrow', $name)
@section('heading', $title)

@section('content')
    <div class="stack-lg bank">
        @if ($stays !== [])
            <div class="notice danger error-summary" role="alert"><strong>This statement cannot be undone now.</strong>
                @foreach ($stays as $refusal)<p>{{ $refusal->sentence }}</p>@endforeach
            </div>
            <section class="panel" aria-labelledby="ur-h">
                <h2 id="ur-h">Finished statements of {{ $name }}</h2>
                @include('bank.statements.list', ['here' => $statement->id])
            </section>
        @else
            @include('books.partials.problems', ['title' => 'The statement wasn\'t undone.'])
            <form method="post" action="{{ route('bank.statements.undo.store', $statement) }}" class="panel" novalidate aria-label="Undo the statement">
                @csrf
                <dl class="entry-facts">
                    <div><dt>Account</dt><dd>{{ $name }}</dd></div>
                    <div><dt>Closing balance</dt><dd>{{ BankPages::balanceWords($account, $statement->closing_minor) }}</dd></div>
                    <div><dt>Finished</dt><dd><time datetime="{{ $on }}">{{ Figures::words($on) }}</time>@if (isset($names[$statement->finished_by])) by {{ $names[$statement->finished_by] }}@endif</dd></div>
                </dl>
                <ul class="defs">
                    <li>@if ($before !== null){{ $name }} is then reconciled through <time datetime="{{ $before }}">{{ Figures::words($before) }}</time>, the statement before this one.@else{{ $name }} is then reconciled through no date; it goes back to its start of {{ Figures::words(Dates::plain((string) $start?->start_date)) }}.@endif</li>
                    <li>Its bank lines stay matched. They are unlocked, so a match can be taken off again.</li>
                    <li>It posts nothing.</li>
                    <li><strong>The statement and this undo both stay in the history. Its report is then not drawn again; finishing it again makes a new one.</strong></li>
                </ul>
                <div class="form-grid facts-note">
                    <div class="field span-all"><label for="u-reason">Reason</label><textarea id="u-reason" name="reason" rows="2" maxlength="{{ Reconciliations::REASON_LIMIT }}" {!! $problems->attributes('u-reason') !!}>{{ $reason }}</textarea>@include('books.partials.field-error', ['id' => 'u-reason'])</div>
                </div>
                <div class="cluster form-actions"><button type="submit" class="button primary">Undo the statement</button><a class="button secondary" href="{{ route('bank.statements.show', $statement) }}">Leave it finished</a></div>
            </form>
        @endif
    </div>
@endsection
