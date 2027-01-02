@extends('anvil-ui::layouts.app')

{{--
    A contact's page, or a new contact (ContactsController; mockups/books-0.6, contact and
    contact-errors).
      contact   App\Models\Contact, or null for a new one
      values    name, is_customer, is_vendor, email, phone, address, note
      problems  App\Http\Books\Problems
      today     the balances' date
      owes      what the contact owes you today (Money), or null
      owed      what you owe the contact today (Money), or null
      lines     a page of the lines that name the contact, newest first (with number, entry_memo,
                account); lineCount, all of them; page, pages and perPage (mockups/books-0.14, BM404)
      account   a vendor's default account as chosen ('' is none), or null when it is not marked a
                vendor; with accounts, the groups offered, and accountNotOffered, the chosen one when
                it is not among them (mockups/books-0.8, BM180)
      terms     a vendor's payment terms in days as typed ('' is none), or null as for account;
                asked for when asksTerms: once bills have a start date
    A customer also shows its invoicing terms and exemption, with the way to change them under
    Sales (mockups/books-0.7, customer-form). Any other contact shows only whether it is charged
    sales tax, with the way to change that in the same form (R236).
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Core\Money')
@use('App\Http\Books\Choices')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $heading = $contact === null ? 'Add a contact' : $contact->name;
    $editable = auth()->user()?->can('manage-contacts') ?? false;
@endphp

@section('title', $heading)
@section('eyebrow', 'Contacts')
@section('heading', $heading)

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The contact wasn\'t saved.'])
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif

        <form method="post" action="{{ $contact === null ? route('contacts.store') : route('contacts.update', $contact) }}" class="panel" novalidate aria-label="The contact">
            @csrf
            <div class="form-grid">
                <div class="field span-all"><label for="ct-name">Name</label><input id="ct-name" name="name" maxlength="200" value="{{ $values['name'] }}" {!! $problems->attributes('ct-name') !!}>@include('books.partials.field-error', ['id' => 'ct-name'])</div>
                <fieldset class="field span-all" @if ($problems->field('ct-kind') !== null) aria-describedby="ct-kind-error" @endif><legend class="field-label">Kind</legend>
                    <div class="choice-row"><label class="choice"><input type="checkbox" id="ct-customer" name="customer" value="1" @checked($values['is_customer'])> Customer</label><label class="choice"><input type="checkbox" id="ct-vendor" name="vendor" value="1" @checked($values['is_vendor'])> Vendor</label></div>
                    @if ($problems->field('ct-kind') === null)<p class="help">A customer, a vendor, or both. Neither, for someone who has not bought or sold anything yet.</p>@endif
                    @include('books.partials.field-error', ['id' => 'ct-kind'])
                </fieldset>
                <div class="field"><label for="ct-email">Email</label><input type="email" id="ct-email" name="email" maxlength="255" value="{{ $values['email'] }}" {!! $problems->attributes('ct-email') !!}>@include('books.partials.field-error', ['id' => 'ct-email'])</div>
                <div class="field"><label for="ct-phone">Phone</label><input type="tel" id="ct-phone" name="phone" maxlength="40" value="{{ $values['phone'] }}" {!! $problems->attributes('ct-phone') !!}>@include('books.partials.field-error', ['id' => 'ct-phone'])</div>
                <div class="field span-all"><label for="ct-address">Address</label><textarea id="ct-address" name="address" rows="3" {!! $problems->attributes('ct-address') !!}>{{ $values['address'] }}</textarea>@include('books.partials.field-error', ['id' => 'ct-address'])</div>
                <div class="field span-all"><label for="ct-note">Note</label><textarea id="ct-note" name="note" rows="2" {!! $problems->attributes('ct-note') !!}>{{ $values['note'] }}</textarea>@include('books.partials.field-error', ['id' => 'ct-note'])</div>
            </div>
            @if ($account !== null)
                <h2 class="field-label">{{ $asksTerms ? 'Expenses and bills' : 'Expenses' }}</h2>
                <div class="form-grid">
                    <div class="field span-all"><label for="ct-default">Default account</label><select id="ct-default" name="default_account" {!! $problems->attributesWithHelp('ct-default') !!}>
                        <option value="">None</option>
                        @include('expenses.partials.options', ['groups' => $accounts, 'chosen' => $account])
                        @if ($accountNotOffered !== null)
                            <optgroup label="Not offered"><option value="{{ $accountNotOffered->id }}" selected>{{ Choices::accountLabel($accountNotOffered) }}</option></optgroup>
                        @endif
                    </select><p class="help" id="ct-default-help">The account the first line of a new expense {{ $asksTerms ? 'or bill of' : 'to' }} {{ $contact === null ? 'this vendor' : $contact->name }} starts with. It only fills the form: changing it changes nothing recorded.@if ($contact !== null && $contact->is_vendor) What it {{ $asksTerms ? 'is owed and was paid' : 'was paid' }} is on its <a href="{{ route('expenses.vendors.show', $contact) }}">vendor page</a>.@endif</p>@include('books.partials.field-error', ['id' => 'ct-default'])</div>
                </div>
            @endif
            @if ($terms !== null && $asksTerms)
                <h2 class="field-label">Bills</h2>
                <div class="form-grid">
                    <div class="field"><label for="ct-terms">Payment terms, in days</label><input class="amount-in" id="ct-terms" name="vendor_terms" inputmode="numeric" autocomplete="off" maxlength="3" value="{{ $terms }}" {!! $problems->attributesWithHelp('ct-terms') !!}><p class="help" id="ct-terms-help">How long after its date a bill is due: 0 is due on receipt. It fills the due date of a new bill, which can be typed over. Left empty, a bill is due on its own date.</p>@include('books.partials.field-error', ['id' => 'ct-terms'])</div>
                </div>
            @endif
            @if ($editable)
                <div class="cluster form-actions"><button type="submit" class="button primary">Save</button><a class="button secondary" href="{{ route('contacts') }}">Cancel</a></div>
            @endif
        </form>

        @if ($contact !== null && $contact->is_customer && \Illuminate\Support\Facades\Route::has('sales.customers.edit'))
            <section class="panel" aria-labelledby="ct-invoicing">
                <div class="panel-heading"><div><h2 id="ct-invoicing">Invoicing</h2></div></div>
                <dl class="figure-rows">
                    <div><dt>Payment terms</dt><dd>{{ $contact->terms_days === null ? 'The default' : ((int) $contact->terms_days === 0 ? 'Due on receipt' : 'Net '.$contact->terms_days) }}</dd></div>
                    <div><dt>Sales tax</dt><dd>{{ $contact->tax_exempt ? 'Tax-exempt' : 'Charged' }}</dd></div>
                </dl>
                @if ($contact->tax_exempt && $contact->tax_exempt_note !== null)
                    <p>{{ $contact->tax_exempt_note }}</p>
                @endif
                <p>Its invoices, payments and credit, with what it owes, are on <a href="{{ route('sales.customer', $contact) }}">{{ $contact->name }}'s customer page</a>.</p>
                @if ($editable && (auth()->user()?->can('manage-sales') ?? false))
                    <div class="cluster"><a class="button secondary" href="{{ route('sales.customers.edit', $contact) }}">Change terms and tax</a>@if ($contact->retired_at === null)<a class="button secondary" href="{{ route('sales.drafts.create', ['customer' => $contact->id]) }}">New invoice</a>@endif<a class="button secondary" href="{{ route('sales.payments.create', ['customer' => $contact->id]) }}">Record a payment</a><a class="button secondary" href="{{ route('sales.credit.apply', ['customer' => $contact->id]) }}">Apply credit</a><a class="button secondary" href="{{ route('sales.refunds.create', ['customer' => $contact->id]) }}">Refund credit</a></div>
                @endif
            </section>
        @elseif ($contact !== null && \Illuminate\Support\Facades\Route::has('sales.customers.edit'))
            <section class="panel" aria-labelledby="ct-sales-tax">
                <div class="panel-heading"><div><h2 id="ct-sales-tax">Sales tax</h2></div></div>
                <dl class="figure-rows">
                    <div><dt>Sales tax</dt><dd>{{ $contact->tax_exempt ? 'Tax-exempt' : 'Charged' }}</dd></div>
                </dl>
                @if ($contact->tax_exempt && $contact->tax_exempt_note !== null)
                    <p>{{ $contact->tax_exempt_note }}</p>
                @endif
                @if ($editable && (auth()->user()?->can('manage-sales') ?? false))
                    <div class="cluster"><a class="button secondary" href="{{ route('sales.customers.edit', $contact) }}">Change sales tax</a></div>
                @endif
            </section>
        @endif

        @if ($contact !== null)
            @if ($owes !== null || $contact->is_customer)
                <section class="panel" aria-labelledby="ct-owes">
                    <div class="panel-heading"><div><h2 id="ct-owes">Owes you</h2></div></div>
                    <dl class="figure-rows"><div><dt>On {{ Figures::words($today) }}</dt><dd>{{ Figures::money($owes ?? Money::zero()) }}</dd></div></dl>
                </section>
            @endif
            @if ($owed !== null || $contact->is_vendor)
                <section class="panel" aria-labelledby="ct-owed">
                    <div class="panel-heading"><div><h2 id="ct-owed">You owe</h2></div></div>
                    <dl class="figure-rows"><div><dt>On {{ Figures::words($today) }}</dt><dd>{{ Figures::money($owed ?? Money::zero()) }}</dd></div></dl>
                </section>
            @endif

            <section class="panel" aria-labelledby="ct-lines">
                <div class="panel-heading"><div><h2 id="ct-lines">Lines that name {{ $contact->name }}</h2>@if ($lineCount > 0)<p class="muted small">{{ Figures::count($lineCount, 'line', 'lines') }}{{ $pages > 1 ? ", {$perPage} to a page" : ($lineCount > 1 ? ', newest first' : '') }}</p>@endif</div></div>
                @if ($lines->isEmpty())
                    <p>No line names {{ $contact->name }} yet.</p>
                @else
                    <table class="amount-table rtable dense">
                        <caption class="visually-hidden">Lines that name {{ $contact->name }}{{ $pages > 1 ? ", page {$page} of {$pages}" : '' }}</caption>
                        <thead><tr><th scope="col">Number</th><th scope="col">Date</th><th scope="col">Account</th><th scope="col">Memo</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th></tr></thead>
                        <tbody>
                            @foreach ($lines as $line)
                                @php($amount = $line->amount())
                                <tr>
                                    <td class="lead"><a class="entry-no" href="{{ route('journal.entry', $line->entry_id) }}">{{ $line->number }}</a></td>
                                    <td data-label="Date"><time datetime="{{ Dates::plain($line->entry_date) }}">{{ Figures::short(Dates::plain($line->entry_date)) }}</time></td>
                                    <td data-label="Account">{{ $line->account?->code }} {{ $line->account?->name }}</td>
                                    <td class="full" data-label="Memo">{{ $line->memo ?? $line->entry_memo }}</td>
                                    <td class="num" data-label="Debit">{{ $amount->isPositive() ? $amount->plain() : '' }}</td>
                                    <td class="num" data-label="Credit">{{ $amount->isNegative() ? $amount->plain() : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($pages > 1)
                        @php($from = ($page - 1) * $perPage + 1)
                        <nav class="pager" aria-label="Pages of lines">
                            <p>Lines {{ number_format($from) }} to {{ number_format($from + $lines->count() - 1) }} of {{ number_format($lineCount) }}, newest first.</p>
                            <div class="cluster">
                                @if ($page > 1)
                                    <a class="button secondary small" href="{{ route('contacts.show', $page === 2 ? $contact : ['contact' => $contact, 'page' => $page - 1]) }}#ct-lines">Page {{ $page - 1 }}</a>
                                @endif
                                @if ($page < $pages)
                                    <a class="button secondary small" href="{{ route('contacts.show', ['contact' => $contact, 'page' => $page + 1]) }}#ct-lines">Page {{ $page + 1 }}</a>
                                @endif
                            </div>
                        </nav>
                    @endif
                @endif
            </section>

            @if ($editable)
                <section class="panel" aria-labelledby="ct-retire">
                    @if ($contact->retired_at !== null)
                        <div class="panel-heading"><div><h2 id="ct-retire">Retired on {{ Figures::words(Clock::local($contact->retired_at)->format('Y-m-d')) }}</h2></div></div>
                        <p>A retired contact stays on every line and report that names it, and is not offered for new lines. Bring it back to offer it again.</p>
                        <form method="post" action="{{ route('contacts.restore', $contact) }}" class="cluster">@csrf<button type="submit" class="button secondary">Bring back {{ $contact->name }}</button></form>
                    @else
                        <div class="panel-heading"><div><h2 id="ct-retire">Retire this contact</h2></div></div>
                        <p>A retired contact stays on every line and report that names it, and is not offered for new lines. Nothing about it is deleted.</p>
                        <form method="post" action="{{ route('contacts.retire', $contact) }}" class="cluster">@csrf<button type="submit" class="button secondary">Retire {{ $contact->name }}</button></form>
                    @endif
                </section>
            @endif
        @endif
    </div>
@endsection
