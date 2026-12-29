@extends('anvil-ui::layouts.app')

{{--
    A customer's form (CustomersController; mockups/books-0.7, customer-form): the contact's
    details and its invoicing terms and tax exemption, saved together. For a contact who is not a
    customer it is where the tax exemption is changed (R236), in words that don't call them one.
      contact       App\Models\Contact, or null for a new customer
      values        name, is_customer, is_vendor, email, phone, address, terms, tax_exempt,
                    tax_exempt_note: as typed
      problems      App\Http\Books\Problems
      defaultTerms  the install's terms, in days
--}}

@php
    $heading = $contact === null ? 'Add a customer' : $contact->name;
    $action = $contact === null ? route('sales.customers.store') : route('sales.customers.update', $contact);
    $customer = $contact === null || $contact->is_customer;
    $back = $contact === null ? route('sales.customers') : route($customer ? 'sales.customer' : 'contacts.show', $contact);
@endphp

@section('title', $heading)
@section('eyebrow', $customer ? 'Customer' : 'Contact')
@section('heading', $heading)

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => $customer ? 'The customer wasn\'t saved.' : 'The contact wasn\'t saved.'])

        <form method="post" action="{{ $action }}" class="panel" novalidate aria-label="{{ $customer ? 'The customer' : 'The contact' }}">
            @csrf
            <div class="form-grid">
                <div class="field span-all"><label for="ct-name">Name</label><input id="ct-name" name="name" maxlength="200" value="{{ $values['name'] }}" {!! $problems->attributes('ct-name') !!}>@include('books.partials.field-error', ['id' => 'ct-name'])</div>
                <fieldset class="field span-all" @if ($contact === null) aria-describedby="ct-kind-help" @elseif ($problems->field('ct-kind') !== null) aria-describedby="ct-kind-error" @endif><legend class="field-label">Kind</legend>
                    <div class="choice-row"><label class="choice"><input type="checkbox" id="ct-customer" name="customer" value="1" @checked($values['is_customer']) @disabled($contact === null)> Customer</label><label class="choice"><input type="checkbox" id="ct-vendor" name="vendor" value="1" @checked($values['is_vendor'])> Vendor</label></div>
                    @if ($contact === null)<p class="help" id="ct-kind-help">Added here, they are always a customer. Tick Vendor too if you also buy from them.</p>@endif
                    @include('books.partials.field-error', ['id' => 'ct-kind'])
                </fieldset>
                <div class="field"><label for="ct-email">Email</label><input type="email" id="ct-email" name="email" maxlength="255" value="{{ $values['email'] }}" {!! $problems->attributesWithHelp('ct-email') !!}><p class="help" id="ct-email-help">Printed on invoices under the billing address.</p>@include('books.partials.field-error', ['id' => 'ct-email'])</div>
                <div class="field"><label for="ct-phone">Phone</label><input type="tel" id="ct-phone" name="phone" maxlength="40" value="{{ $values['phone'] }}" {!! $problems->attributes('ct-phone') !!}>@include('books.partials.field-error', ['id' => 'ct-phone'])</div>
                <div class="field span-all"><label for="ct-address">Billing address</label><textarea id="ct-address" name="address" rows="3" {!! $problems->attributesWithHelp('ct-address') !!}>{{ $values['address'] }}</textarea><p class="help" id="ct-address-help">Printed on invoices and statements.</p>@include('books.partials.field-error', ['id' => 'ct-address'])</div>
            </div>
            <h2 class="field-label">Invoicing</h2>
            <div class="form-grid">
                <div class="field"><label for="ct-terms">Payment terms, in days</label><input id="ct-terms" name="terms_days" inputmode="numeric" autocomplete="off" value="{{ $values['terms'] }}" {!! $problems->attributesWithHelp('ct-terms') !!}><p class="help" id="ct-terms-help">{{ $customer ? '' : 'Only for a customer: tick Customer above to change them. ' }}Empty: the default, net {{ $defaultTerms }}. 0: due on receipt.</p>@include('books.partials.field-error', ['id' => 'ct-terms'])</div>
                <fieldset class="field span-all"><legend class="field-label">Sales tax</legend><label class="choice"><input type="checkbox" id="ct-exempt" name="tax_exempt" value="1" @checked($values['tax_exempt'])> Tax-exempt: charge {{ $customer ? 'this customer' : 'them' }} no sales tax</label></fieldset>
                <div class="field span-all"><label for="ct-exempt-note">Exemption note</label><textarea id="ct-exempt-note" name="tax_exempt_note" maxlength="200" rows="2" {!! $problems->attributesWithHelp('ct-exempt-note') !!}>{{ $values['tax_exempt_note'] }}</textarea><p class="help" id="ct-exempt-note-help">{{ $customer ? 'Up to 200 characters, printed on every invoice to this customer. Their taxable lines are reported as exempt sales.' : 'Up to 200 characters, printed on every estimate and invoice to them. The taxable lines of their invoices are reported as exempt sales.' }}</p>@include('books.partials.field-error', ['id' => 'ct-exempt-note'])</div>
            </div>
            <div class="cluster form-actions"><button type="submit" class="button primary">Save</button><a class="button secondary" href="{{ $back }}">Cancel</a></div>
        </form>
    </div>
@endsection
