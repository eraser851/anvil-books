@extends('anvil-ui::layouts.app')

{{--
    A bank rule (RulesController; mockups/books-0.9: rule-edit, rule-remember).
      form      App\Http\Banking\RuleForm
      rule      App\Models\BankRule changed, or null for a new one; place, its number
      match     App\Models\BankMatch it is remembered from, or null; line, its App\Models\BankLine
      problems  App\Http\Books\Problems
      chart, moneyAccounts, lineAccounts, vendors
--}}

@use('App\Http\Banking\RuleForm')
@use('App\Http\Banking\RuleWords')
@use('App\Http\Books\Choices')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $title = match (true) { $rule !== null => "Edit rule {$place}", $match !== null => 'Remember this', default => 'New rule' };
    $save = $match !== null ? 'Save this rule' : 'Save the rule';
    $toAccounts = array_merge($lineAccounts, array_map(static fn (array $group): array => ['label' => 'For a transfer: '.lcfirst($group['label'])] + $group, $moneyAccounts));
    $offered = static fn (array $groups): array => array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $groups)));
    $lineDate = $line === null ? null : Dates::plain($line->line_date);
@endphp

@section('title', $title)
@section('eyebrow', $rule !== null ? 'Rules' : 'Bank')
@section('heading', $title)

@section('content')
    <p class="page-lead">@if ($match !== null && $lineDate !== null)Filled in from the line of <time datetime="{{ $lineDate }}">{{ Figures::words($lineDate) }}</time> you recorded. Change what should be wider or narrower.@else{{ 'When the bank writes these words and nothing in the books agrees, Anvil Books suggests this.' }}@endif</p>
    <div class="stack-lg bank">
        @include('books.partials.problems', ['title' => 'The rule wasn\'t saved.'])
        <form method="post" action="{{ $rule === null ? route('bank.rules.store') : route('bank.rules.update', $rule) }}" class="panel" novalidate aria-label="{{ $title }}">
            @csrf
            <button type="submit" name="action" value="save" hidden tabindex="-1">{{ $save }}</button>
            @if ($match !== null)<input type="hidden" name="match" value="{{ $match->id }}">@endif
            <h2 class="field-label">When</h2>
            <div class="form-grid">
                <div class="field"><label for="r-acc">The line is on</label><select id="r-acc" name="account" {!! $problems->attributes('r-acc') !!}>
                    <option value="">Any account</option>
                    @include('expenses.partials.options', ['groups' => $moneyAccounts, 'chosen' => $form->account])
                    @if ($form->account !== '' && ! in_array($form->account, $offered($moneyAccounts), true) && ($sent = $chart->get((int) $form->account)) !== null)
                        <optgroup label="As it is, not offered"><option value="{{ $sent->id }}" selected>{{ Choices::accountLabel($sent) }}</option></optgroup>
                    @endif
                </select>@include('books.partials.field-error', ['id' => 'r-acc'])</div>
                <div class="field"><label for="r-dir">Which way</label><select id="r-dir" name="way" {!! $problems->attributesWithHelp('r-dir') !!}>
                    @foreach (RuleWords::WAY as $value => $words)<option value="{{ $value }}" @selected($value === $form->way)>{{ $words }}</option>@endforeach
                </select><p class="help" id="r-dir-help">Only a transfer can go either way.</p>@include('books.partials.field-error', ['id' => 'r-dir'])</div>
                <div class="field"><label for="r-how">The description</label><select id="r-how" name="how" {!! $problems->attributes('r-how') !!}>
                    @foreach (RuleWords::HOW as $value => $words)<option value="{{ $value }}" @selected($value === $form->how)>{{ $words }}</option>@endforeach
                </select>@include('books.partials.field-error', ['id' => 'r-how'])</div>
                <div class="field"><label for="r-text">These words</label><input id="r-text" name="text" maxlength="255" autocomplete="off" value="{{ $form->text }}" {!! $problems->attributesWithHelp('r-text') !!}><p class="help" id="r-text-help">Capitals make no difference.</p>@include('books.partials.field-error', ['id' => 'r-text'])</div>
                <div class="field"><label for="r-amt">And the amount is exactly</label><input class="amount-in" id="r-amt" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->amount }}" {!! $problems->attributesWithHelp('r-amt') !!}><p class="help" id="r-amt-help">Leave empty for any amount.</p>@include('books.partials.field-error', ['id' => 'r-amt'])</div>
            </div>
            <hr>
            <h2 class="field-label">Suggest</h2>
            <div class="form-grid">
                <div class="field"><label for="r-kind">Record as</label><select id="r-kind" name="kind" {!! $problems->attributes('r-kind') !!}>
                    @foreach (RuleForm::KINDS as $value => $words)<option value="{{ $value }}" @selected($value === $form->kind)>{{ $words }}</option>@endforeach
                </select>@include('books.partials.field-error', ['id' => 'r-kind'])</div>
                <div class="field"><label for="r-vendor">Vendor</label><select id="r-vendor" name="vendor" {!! $problems->attributes('r-vendor') !!}>
                    <option value="">No vendor</option>
                    @foreach ($vendors as [$id, $label])<option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>@endforeach
                </select>@include('books.partials.field-error', ['id' => 'r-vendor'])</div>
                <div class="field"><label for="r-to">Account</label><select id="r-to" name="to" {!! $problems->attributesWithHelp('r-to') !!}>
                    <option value="">Choose an account</option>
                    @include('expenses.partials.options', ['groups' => $toAccounts, 'chosen' => $form->to])
                    @if ($form->to !== '' && ! in_array($form->to, $offered($toAccounts), true) && ($sent = $chart->get((int) $form->to)) !== null)
                        <optgroup label="As it is, not offered"><option value="{{ $sent->id }}" selected>{{ Choices::accountLabel($sent) }}</option></optgroup>
                    @endif
                </select><p class="help" id="r-to-help">What an expense is for, what a refund lowers, or a transfer's other account.</p>@include('books.partials.field-error', ['id' => 'r-to'])</div>
                <div class="field"><label for="r-memo">Memo</label><input id="r-memo" name="memo" maxlength="500" autocomplete="off" value="{{ $form->memo }}" {!! $problems->attributesWithHelp('r-memo') !!}><p class="help" id="r-memo-help">Leave empty for the bank's own words.</p>@include('books.partials.field-error', ['id' => 'r-memo'])</div>
            </div>
            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="save">{{ $save }}</button>
                <a class="button secondary" href="{{ $match !== null ? route('bank.account', $match->account_id) : route('bank.rules') }}">{{ $match !== null ? 'No rule' : 'Cancel' }}</a>
                @if ($rule !== null)<button type="submit" class="button secondary" name="action" value="remove">Remove this rule</button>@endif
            </div>
            <p class="help">@if ($match !== null)Nothing is saved until you choose Save this rule. @endif{{ 'A rule suggests; it never records. Each change to a rule is in the history.' }}</p>
        </form>
    </div>
@endsection
