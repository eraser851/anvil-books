@extends('anvil-ui::layouts.app')

{{--
    "Issue this invoice?" (InvoiceDraftsController@confirm; mockups/books-0.7,
    invoice-issue-confirm): what issuing does, with the number the invoice takes.
      draft     App\Models\InvoiceDraft
      view      App\Invoicing\DraftView: nothing stops it issuing
      number    the number it takes ("INV-1045")
      estimate  App\Models\Estimate its lines were copied from, or null (said on this page only)
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')

@php
    $total = Money::ofMinor($view->figures->totalMinor)->format();
    $customer = (string) $view->contact?->name;
    $what = $view->figures->taxMinor !== 0 ? 'income and sales tax up' : 'income up';
@endphp

@section('title', 'Issue this invoice?')
@section('eyebrow', 'Sales')
@section('heading', 'Issue this invoice?')

@section('content')
    <div class="stack-lg">
        <section class="panel" aria-labelledby="ic-what">
            <h2 id="ic-what" class="visually-hidden">What issuing does</h2>
            <dl class="entry-facts">
                <div><dt>Customer</dt><dd>{{ $customer }}</dd></div>
                <div><dt>Issue date</dt><dd><time datetime="{{ $view->issueDate }}">{{ Figures::words($view->issueDate) }}</time></dd></div>
                <div><dt>Due date</dt><dd><time datetime="{{ $view->dueDate }}">{{ Figures::words($view->dueDate) }}</time></dd></div>
                <div><dt>Total</dt><dd>{{ $total }}</dd></div>
            </dl>
            <ul class="defs">
                <li>It takes the number <strong>{{ $number }}</strong>, the next in the invoice sequence.</li>
                <li>It posts to the books on <time datetime="{{ $view->issueDate }}">{{ Figures::words($view->issueDate) }}</time>: receivables up by {{ $total }} for {{ $customer }}, {{ $what }}.</li>
                @if ($view->makesCustomer)
                    <li><strong>{{ $customer }} is not a customer yet.</strong> Issuing this invoice makes them one.</li>
                @endif
                @if ($estimate !== null)
                    <li>It was copied from the estimate <a class="entry-no" href="{{ route('sales.estimates.show', $estimate) }}">{{ $estimate->number }}</a>. The invoice does not name the estimate.</li>
                @endif
                <li>Its PDF is made and stored, and is never made again.</li>
                <li><strong>After this it can't be edited.</strong> A mistake is corrected by voiding it (and copying it to a new draft) or by a credit note.</li>
            </ul>
            <form method="post" action="{{ route('sales.drafts.issue', $draft) }}" class="cluster form-actions">
                @csrf
                <input type="hidden" name="version" value="{{ $draft->version }}">
                <button type="submit" class="button primary">Issue as {{ $number }}</button>
                <a class="button secondary" href="{{ route('sales.drafts.edit', $draft) }}">Back to the draft</a>
            </form>
        </section>
    </div>
@endsection
