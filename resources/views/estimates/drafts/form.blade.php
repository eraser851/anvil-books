@extends('anvil-ui::layouts.app')

{{--
    An estimate being written (EstimateDraftsController; mockups/books-0.13: estimate-draft,
    estimate-draft-replacing, estimate-refused-good-until, estimate-refused-no-lines).
      form              App\Http\Sales\EstimateForm: what is drawn in the fields
      draft             the saved draft, or null for a new estimate
      view              App\Estimates\EstimateDraftView when the fields are the draft as saved, or
                        null (then the totals wait for a save)
      problems          App\Http\Books\Problems
      problemsTitle     the summary's heading
      status            a line of news (saved), or null
      changedElsewhere  the draft was changed in another tab: nothing sent was saved
      contacts          the group's words => list of [id, label]
      chosen            App\Models\Contact the form names, or null
      accounts          list of [id, label]: the income accounts
      items             list of [id, label]
      hasItems          whether any item exists (the item list is offered)
      taxShown          whether lines offer the Taxable choice (a sales tax rate exists)
      replaces          App\Estimates\EstimateReading of the estimate it is to replace, or null
--}}

@use('Anvil\Ui\Icon')
@use('App\Invoicing\InvoicePdfs')

@php
    $newcomer = $chosen !== null && ! $chosen->is_customer;
    $figures = $view?->figures;
    $canAdd = auth()->user()?->can('manage-contacts') ?? false;
@endphp

@section('title', 'New estimate')
@section('eyebrow', 'Sales')
@section('heading', 'New estimate')
@section('actions')
    <span class="chip">Draft</span>
@endsection

@section('content')
    <p class="page-lead">A draft can be changed or discarded. It takes its number and has its PDF stored only when you issue it. An estimate puts nothing in the books.</p>
    <div class="stack-lg">
        @if ($changedElsewhere)
            <div class="notice warning" role="alert"><strong>This draft was changed in another tab or window.</strong> Nothing you sent was saved. Here it is as it was saved there; make your change again.</div>
        @endif

        @include('books.partials.problems', ['title' => $problemsTitle])

        @if ($status)
            <div class="notice success" role="status"><strong>{{ $status }}</strong></div>
        @endif

        @if ($replaces !== null)
            @php($old = $replaces->estimate)
            <div class="notice info" role="status"><strong>This estimate replaces <a class="entry-no" href="{{ route('sales.estimates.show', $old) }}">{{ $old->number }}</a>.</strong> It started with the customer, introduction, lines, notes and terms of {{ $old->number }}: change what is different. @if ($replaces->replacedBy !== null){{ $old->number }} was replaced by <a class="entry-no" href="{{ route('sales.estimates.show', $replaces->replacedBy) }}">{{ $replaces->replacedBy->number }}</a> since, so this draft can't be issued.@else{{ $old->number }} stays {{ $replaces->state->value }} until this one is issued, and then reads replaced.@endif</div>
        @endif

        <form method="post" action="{{ $draft === null ? route('sales.estimates.drafts.store') : route('sales.estimates.drafts.update', $draft) }}" class="panel" novalidate aria-label="Estimate draft">
            @csrf
            {{-- Enter in a field updates the totals: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="form_key" value="{{ $form->key }}">
            @if ($draft !== null)
                <input type="hidden" name="version" value="{{ $form->version ?? $draft->version }}">
            @endif

            <div class="doc-head">
                <div class="field span-2"><label for="d-for">For</label><select id="d-for" name="contact" {!! $newcomer || $canAdd ? $problems->attributesWithHelp('d-for') : $problems->attributes('d-for') !!}>
                    <option value="">Choose a customer or contact</option>
                    @foreach ($contacts as $group => $people)
                        <optgroup label="{{ $group }}">
                            @foreach ($people as [$id, $label])
                                <option value="{{ $id }}" @selected((string) $id === $form->contact)>{{ $label }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>@if ($newcomer)<p class="help" id="d-for-help">{{ $chosen->name }} is not a customer yet. The first invoice issued to them makes them one; an estimate does not.</p>@elseif ($canAdd)<p class="help" id="d-for-help">Not in the list? <a href="{{ route('contacts.create') }}">Add a contact</a> first.</p>@endif @include('books.partials.field-error', ['id' => 'd-for'])</div>
                <div class="field"><label for="d-date">Estimate date</label><input type="date" id="d-date" name="estimate_date" value="{{ $form->date }}" {!! $problems->attributes('d-date') !!}>@include('books.partials.field-error', ['id' => 'd-date'])</div>
                <div class="field"><label for="d-good">Good until</label><input type="date" id="d-good" name="good_until" value="{{ $form->goodUntil }}" {!! $problems->attributesWithHelp('d-good') !!}><p class="help" id="d-good-help">Optional. The last day the offer stands.</p>@include('books.partials.field-error', ['id' => 'd-good'])</div>
            </div>

            <div class="stack-lg">
                <div class="field"><label for="d-intro">Introduction</label><textarea id="d-intro" name="introduction" rows="2" maxlength="2000" {!! $problems->attributesWithHelp('d-intro') !!}>{{ $form->introduction }}</textarea><p class="help" id="d-intro-help">Printed above the lines: what the work is.</p>@include('books.partials.field-error', ['id' => 'd-intro'])</div>
                <div>
                    @include('invoicing.partials.draft-lines', ['form' => $form->typed, 'amounts' => $view === null ? [] : array_column($view->lines, 'amount_minor'), 'wraps' => true])

                    <div class="lines-actions">
                        <button type="submit" class="button secondary small" name="action" value="add">{{ Icon::svg('plus') }}<span>Add a line</span></button>
                        <button type="submit" class="button secondary small" name="action" value="totals">Update totals</button>
                    </div>

                    @if ($figures !== null)
                        @include('invoicing.partials.doc-totals', [
                            'subtotal' => $figures->subtotalMinor,
                            'taxBase' => $figures->taxableMinor,
                            'tax' => $figures->taxMinor,
                            'total' => $figures->totalMinor,
                            'rate' => $figures->rateMillionths,
                            'exempt' => (bool) $view->contact?->tax_exempt,
                            'exemptSales' => $figures->exemptMinor,
                            'customer' => (string) $view->contact?->name,
                            'rateMissing' => $figures->rateMissing,
                            'live' => true,
                        ])
                        <p class="server-note">Worked out when the draft is saved or you choose Update totals: each line rounded to the cent, then the tax once.</p>
                        @if ($figures->taxMinor !== 0)
                            <p class="server-note">{{ InvoicePdfs::ESTIMATE_TAX_SENTENCE }}</p>
                        @endif
                    @else
                        <p class="server-note">The amounts and totals are worked out when the draft is saved or you choose Update totals.</p>
                    @endif
                </div>
            </div>

            <div class="doc-foot">
                <div class="field"><label for="d-notes">Notes</label><textarea id="d-notes" name="notes" rows="2" maxlength="2000" {!! $problems->attributesWithHelp('d-notes') !!}>{{ $form->notes }}</textarea><p class="help" id="d-notes-help">Printed under the total: how long it takes, for example.</p>@include('books.partials.field-error', ['id' => 'd-notes'])</div>
                <div class="field"><label for="d-terms">Terms</label><textarea id="d-terms" name="terms" rows="2" maxlength="2000" {!! $problems->attributesWithHelp('d-terms') !!}>{{ $form->terms }}</textarea><p class="help" id="d-terms-help">Printed under the notes: when the work is invoiced, for example.</p>@include('books.partials.field-error', ['id' => 'd-terms'])</div>
            </div>

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="issue">Issue</button>
                <button type="submit" class="button secondary" name="action" value="save">Save draft</button>
                <button type="submit" class="button secondary" name="action" value="preview">Preview PDF</button>
                <button type="submit" class="button secondary" name="action" value="discard" formnovalidate>Discard draft</button>
            </div>
        </form>
    </div>
@endsection
