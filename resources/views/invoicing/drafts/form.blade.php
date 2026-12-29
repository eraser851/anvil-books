@extends('anvil-ui::layouts.app')

{{--
    An invoice being written (InvoiceDraftsController; mockups/books-0.7, invoice-draft and the
    refused states invoice-draft-closed, invoice-draft-zero, invoice-draft-no-rate,
    invoice-draft-changed, invoice-draft-copied; mockups/books-0.13, invoice-draft-from-estimate).
      form              App\Http\Sales\InvoiceForm: what is drawn in the fields
      draft             the saved draft, or null for a new invoice
      view              App\Invoicing\DraftView when the fields are the draft as saved, or null
                        (then the totals wait for a save)
      problems          App\Http\Books\Problems
      problemsTitle     the summary's heading
      status            a line of news (saved), or null
      changedElsewhere  the draft was changed in another tab: nothing sent was saved
      customers         list of [id, label]
      accounts          list of [id, label]: the income accounts
      items             list of [id, label]
      hasItems          whether any item exists (the item list is offered)
      taxShown          whether lines offer the Taxable choice (a sales tax rate exists)
      defaultTerms      the install's terms, in days
      closedThrough     the lock date, or null
      startDate         the invoicing start date, or null
      copiedFrom        App\Models\Invoice the draft was copied from, or null
      estimate          App\Models\Estimate its lines were copied from, or null (said on this page only)
      newCustomer       the contact chosen that issuing makes a customer (App\Models\Contact), or null
--}}

@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')

@php
    $action = $draft === null ? route('sales.drafts.store') : route('sales.drafts.update', $draft);
    $termsHelp = match (true) {
        $form->terms === '' => 'The customer\'s terms, or the default, net '.$defaultTerms,
        $form->terms !== $form->termsShown => 'Set for this invoice',
        $form->terms === (string) $defaultTerms => 'The default, net '.$defaultTerms,
        $form->terms === '0' => 'The customer\'s terms: due on receipt',
        default => 'The customer\'s terms, net '.$form->terms,
    };
    $amounts = $view === null ? [] : array_column($view->lines, 'amount_minor');
@endphp

@section('title', 'New invoice')
@section('eyebrow', 'Sales')
@section('heading', 'New invoice')
@section('actions')
    <span class="chip">Draft</span>
@endsection

@section('content')
    <p class="page-lead">A draft can be changed or discarded. It takes its number, posts to the books and has its PDF stored only when you issue it.</p>
    <div class="stack-lg">
        @include('invoicing.partials.start-note', ['startDate' => $startDate])

        @if ($changedElsewhere)
            <div class="notice warning" role="alert"><strong>This draft was changed in another tab or window.</strong> Nothing you sent was saved. Here it is as it was saved there; make your change again.</div>
        @endif

        @include('books.partials.problems', ['title' => $problemsTitle])

        @if ($status)
            <div class="notice success" role="status"><strong>{{ $status }}</strong></div>
        @endif

        @if ($copiedFrom !== null)
            <div class="notice info" role="status"><strong>Copied from <a class="entry-no" href="{{ route('sales.invoice', $copiedFrom) }}">{{ $copiedFrom->number }}</a>.</strong> Change what was wrong, then issue: the copy takes a new number, and {{ $copiedFrom->number }} keeps its own.</div>
        @endif

        @if ($estimate !== null)
            <div class="notice info" role="status"><strong>Copied from the estimate <a class="entry-no" href="{{ route('sales.estimates.show', $estimate) }}">{{ $estimate->number }}</a>, for {{ Figures::money(Money::ofMinor($estimate->total_minor)) }}.</strong> Its lines count as invoiced while this draft, or the invoice issued from it, stands. Change anything here: {{ $estimate->number }} keeps its own figures. The invoice does not name the estimate.</div>
        @endif

        @includeWhen($draft !== null, 'recurring.partials.draft-note')

        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Invoices dated after it can be issued.'])

        <form method="post" action="{{ $action }}" class="panel" novalidate aria-label="Invoice draft">
            @csrf
            {{-- Enter in a field updates the totals: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="form_key" value="{{ $form->key }}">
            @if ($draft !== null)
                <input type="hidden" name="version" value="{{ $form->version ?? $draft->version }}">
            @endif
            <input type="hidden" name="terms_shown" value="{{ $form->termsShown }}">
            <input type="hidden" name="due_shown" value="{{ $form->dueShown }}">

            <div class="doc-head">
                <div class="field span-2"><label for="d-customer">Customer</label><select id="d-customer" name="customer" {!! $newCustomer === null ? $problems->attributes('d-customer') : $problems->attributesWithHelp('d-customer') !!}>
                    <option value="">Choose a customer</option>
                    @foreach ($customers as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form->customer)>{{ $label }}</option>
                    @endforeach
                </select>@if ($newCustomer !== null)<p class="help" id="d-customer-help">{{ $newCustomer->name }} is not a customer yet. Issuing this invoice makes them one.</p>@endif @include('books.partials.field-error', ['id' => 'd-customer'])</div>
                <div class="field"><label for="d-date">Issue date</label><input type="date" id="d-date" name="issue_date" value="{{ $form->issueDate }}" {!! $problems->attributes('d-date') !!}>@include('books.partials.field-error', ['id' => 'd-date'])</div>
                <div class="field"><label for="d-terms">Terms, in days</label><input id="d-terms" name="terms" inputmode="numeric" autocomplete="off" value="{{ $form->terms }}" {!! $problems->attributesWithHelp('d-terms') !!}><p class="help" id="d-terms-help">{{ $termsHelp }}</p>@include('books.partials.field-error', ['id' => 'd-terms'])</div>
                <div class="field"><label for="d-due">Due date</label><input type="date" id="d-due" name="due_date" value="{{ $form->dueDate }}" {!! $problems->attributes('d-due') !!}>@include('books.partials.field-error', ['id' => 'd-due'])</div>
            </div>

            @include('invoicing.partials.draft-lines', ['wraps' => true])

            <div class="lines-actions">
                <button type="submit" class="button secondary small" name="action" value="add">{{ Icon::svg('plus') }}<span>Add a line</span></button>
                <button type="submit" class="button secondary small" name="action" value="totals">Update totals</button>
            </div>

            @if ($view !== null)
                @include('invoicing.partials.doc-totals', [
                    'subtotal' => $view->figures->subtotalMinor,
                    'taxBase' => $view->figures->taxableMinor,
                    'tax' => $view->figures->taxMinor,
                    'total' => $view->figures->totalMinor,
                    'rate' => $view->figures->rateMillionths,
                    'exempt' => (bool) $view->contact?->tax_exempt,
                    'exemptSales' => $view->figures->exemptMinor,
                    'customer' => (string) $view->contact?->name,
                    'rateMissing' => $view->figures->rateMissing,
                    'open' => null,
                    'live' => true,
                ])
                <p class="server-note">Worked out when the draft is saved or you choose Update totals: each line rounded to the cent, then the tax once.</p>
            @else
                <p class="server-note">The amounts and totals are worked out when the draft is saved or you choose Update totals.</p>
            @endif

            <div class="doc-foot">
                <div class="field"><label for="d-note">Note to the customer</label><textarea id="d-note" name="note" rows="2" maxlength="2000" {!! $problems->attributesWithHelp('d-note') !!}>{{ $form->note }}</textarea><p class="help" id="d-note-help">Printed on the invoice. The default is set in Settings, Invoicing.</p>@include('books.partials.field-error', ['id' => 'd-note'])</div>
                <div class="field"><label for="d-memo">Private memo</label><textarea id="d-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributesWithHelp('d-memo') !!}>{{ $form->memo }}</textarea><p class="help" id="d-memo-help">For you only: not printed.</p>@include('books.partials.field-error', ['id' => 'd-memo'])</div>
            </div>

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="issue">Issue</button>
                <button type="submit" class="button secondary" name="action" value="save">Save draft</button>
                <button type="submit" class="button secondary" name="action" value="preview">Preview PDF</button>
                <button type="submit" class="button secondary" name="action" value="discard" formnovalidate>Discard draft</button>
            </div>
        </form>

        <section class="panel" aria-labelledby="draft-help">
            <div class="panel-heading"><div><h2 id="draft-help">Taxable lines and items</h2></div></div>
            <ul class="defs">
                <li><strong>Item</strong>: something you sell, saved with its description, price, account and taxable choice. Choosing one fills the line; the line keeps its own copy, so changing the item later changes no invoice.</li>
                <li><strong>Taxable</strong>: a line sales tax applies to. Tax is worked out once for the invoice, on the taxable lines added up, and rounded to the cent.</li>
                <li><strong>A discount</strong> is a line with a minus price, on the income account it lowers.</li>
            </ul>
        </section>
    </div>
@endsection
