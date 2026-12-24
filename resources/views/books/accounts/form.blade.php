@extends('anvil-ui::layouts.app')

{{--
    Adding or changing an account (AccountsController; mockups/books-0.6, account-edit and
    account-code-used).
      account   App\Models\LedgerAccount, or null for a new one
      values    code, name, subtype, description as typed
      problems  App\Http\Books\Problems
      used      whether the account has lines (its type is then fixed)
      activity  year, lines (entry_id, number), balances (list of [date, Money]); null for a new one
      standing  App\Http\Banking\AccountStanding::of(), or null
--}}

@use('Anvil\Core\Clock')
@use('App\Expenses\CardAccounts')
@use('App\Http\Books\Figures')
@use('App\Ledger\Chart')

@php
    $heading = $account === null ? 'Add an account' : $account->code.' '.$account->name;
    $help = fn (string $id): string => $problems->field($id) !== null ? $id.'-help '.$id.'-error' : $id.'-help';
@endphp

@section('title', $heading)
@section('eyebrow', 'Accounts')
@section('heading', $heading)

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The account wasn\'t saved.'])
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif

        <form method="post" action="{{ $account === null ? route('accounts.store') : route('accounts.update', $account) }}" class="panel" novalidate aria-label="The account">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="acc-code">Code</label><input id="acc-code" name="code" inputmode="numeric" maxlength="6" value="{{ $values['code'] }}" aria-describedby="{{ $help('acc-code') }}" @if ($problems->field('acc-code') !== null) aria-invalid="true" @endif><p class="help" id="acc-code-help">3 to 6 digits, used once.</p>@include('books.partials.field-error', ['id' => 'acc-code'])</div>
                <div class="field"><label for="acc-name">Name</label><input id="acc-name" name="name" maxlength="120" value="{{ $values['name'] }}" {!! $problems->attributes('acc-name') !!}>@include('books.partials.field-error', ['id' => 'acc-name'])</div>
                @if ($used)
                    <div class="field"><span class="field-label" id="acc-type-label">Type</span><p class="readonly-value" aria-labelledby="acc-type-label">{{ Chart::TYPE_LABELS[$account->type] }}</p><p class="help">The type can't change: entries are posted to this account.</p></div>
                    <div class="field"><label for="acc-sub">Subtype</label><select id="acc-sub" name="subtype" aria-describedby="{{ $help('acc-sub') }}" @if ($problems->field('acc-sub') !== null) aria-invalid="true" @endif>
                        @foreach (Chart::SUBTYPES as $subtype => $type)
                            @continue($type !== $account->type)
                            <option value="{{ $subtype }}" @selected($values['subtype'] === $subtype)>{{ Chart::SUBTYPE_LABELS[$subtype] }}</option>
                        @endforeach
                    </select><p class="help" id="acc-sub-help">Groups the account on the reports.</p>@include('books.partials.field-error', ['id' => 'acc-sub'])</div>
                @else
                    <div class="field"><label for="acc-sub">Type and subtype</label><select id="acc-sub" name="subtype" aria-describedby="{{ $help('acc-sub') }}" @if ($problems->field('acc-sub') !== null) aria-invalid="true" @endif>
                        <option value="">Choose a subtype</option>
                        @foreach (Chart::TYPE_LABELS as $type => $typeLabel)
                            <optgroup label="{{ $typeLabel }}">
                                @foreach (Chart::SUBTYPES as $subtype => $ofType)
                                    @continue($ofType !== $type)
                                    <option value="{{ $subtype }}" @selected($values['subtype'] === $subtype)>{{ Chart::SUBTYPE_LABELS[$subtype] }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select><p class="help" id="acc-sub-help">The type follows the subtype, and is fixed once entries are posted to the account. The subtype groups it on the reports.</p>@include('books.partials.field-error', ['id' => 'acc-sub'])</div>
                @endif
                <div class="field span-all"><label for="acc-desc">Description</label><textarea id="acc-desc" name="description" rows="2" {!! $problems->attributes('acc-desc') !!}>{{ $values['description'] }}</textarea>@include('books.partials.field-error', ['id' => 'acc-desc'])</div>
            </div>
            <div class="cluster form-actions"><button type="submit" class="button primary">Save</button><a class="button secondary" href="{{ route('accounts') }}">Cancel</a></div>
        </form>

        @if ($account !== null)
            <section class="panel" aria-labelledby="acc-activity">
                <div class="panel-heading"><div><p class="eyebrow">On this account</p><h2 id="acc-activity">Activity</h2></div></div>
                <dl class="figure-rows">
                    @php
                        $entries = $activity['lines']->unique('entry_id')->values();
                        $shown = $entries->take(6)->all();
                        $more = max(0, $entries->count() - 6);
                    @endphp
                    <div><dt>Lines in {{ $activity['year'] }}</dt><dd>{{ $activity['lines']->count() }}@if ($shown !== []): @foreach ($shown as $i => $line)@if ($i > 0){{ $i === count($shown) - 1 && $more === 0 ? ' and ' : ', ' }}@endif<a class="entry-no" href="{{ route('journal.entry', $line->entry_id) }}">{{ $line->number }}</a>@endforeach @if ($more > 0) and {{ $more }} more @endif @endif</dd></div>
                    @foreach ($activity['balances'] as [$date, $balance])
                        <div><dt>Balance on {{ Figures::words($date) }}</dt><dd>{{ Figures::money($balance) }}</dd></div>
                    @endforeach
                </dl>
                <p class="card-foot"><a class="button secondary small" href="{{ route('reports.ledger', ['account' => $account->id]) }}">General ledger</a>@if ($account->subtype === CardAccounts::SUBTYPE) <a class="button secondary small" href="{{ route('accounts.card', $account) }}">What the card is owed</a>@endif</p>
            </section>

            @include('bank.partials.standing')

            <section class="panel" aria-labelledby="acc-retire">
                @if ($account->retired_at !== null)
                    @php($retiredOn = Clock::local($account->retired_at)->format('Y-m-d'))
                    <div class="panel-heading"><div><p class="eyebrow">Retired</p><h2 id="acc-retire">Retired on {{ Figures::words($retiredOn) }}</h2></div></div>
                    <p>A retired account takes no new lines and stays on every report for the dates it was used. Bring it back to post to it again.</p>
                    <form method="post" action="{{ route('accounts.restore', $account) }}" class="cluster">@csrf<button type="submit" class="button secondary">Bring back {{ $account->code }} {{ $account->name }}</button></form>
                @else
                    <div class="panel-heading"><div><p class="eyebrow">Retiring</p><h2 id="acc-retire">Retire this account</h2></div></div>
                    <p>A retired account takes no new lines and stays on every report for the dates it was used. It can be retired only with no balance; an account with lines is never deleted.</p>
                    <form method="post" action="{{ route('accounts.retire', $account) }}" class="cluster">@csrf<button type="submit" class="button secondary">Retire {{ $account->code }} {{ $account->name }}</button></form>
                @endif
            </section>
        @endif
    </div>
@endsection
