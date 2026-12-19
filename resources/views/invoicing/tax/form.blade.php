@extends('anvil-ui::layouts.app')

{{--
    Add a sales tax rate (SalesTaxController; mockups/books-0.7, sales-tax-rate).
      values    name, rate, starts_on: as typed
      problems  App\Http\Books\Problems
      rates     rate, starts_on, until: the rates now, earliest first
      today     today's date
      now       the rate in force today (SalesTaxRate), or null
--}}

@use('App\Http\Books\Figures')
@use('App\Invoicing\InvoiceArithmetic')

@section('title', 'Add a rate')
@section('eyebrow', 'Sales tax')
@section('heading', 'Add a rate')

@section('content')
    <p class="page-lead">A change of rate is a new rate with its start date. Invoices issued from that date use it; earlier invoices keep theirs.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The rate wasn\'t added.'])
        <form method="post" action="{{ route('sales.tax.store') }}" class="panel" novalidate aria-label="Sales tax rate">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="tr-name">Name</label><input id="tr-name" name="name" maxlength="60" value="{{ $values['name'] }}" {!! $problems->attributesWithHelp('tr-name') !!}><p class="help" id="tr-name-help">Printed on invoices beside the tax.</p>@include('books.partials.field-error', ['id' => 'tr-name'])</div>
                <div class="field"><label for="tr-rate">Rate, in percent</label><input id="tr-rate" name="rate" inputmode="decimal" autocomplete="off" value="{{ $values['rate'] }}" class="qty-in" {!! $problems->attributesWithHelp('tr-rate') !!}><p class="help" id="tr-rate-help">Up to four places: 8.875 is 8.875%.</p>@include('books.partials.field-error', ['id' => 'tr-rate'])</div>
                <div class="field"><label for="tr-start">Starts on</label><input type="date" id="tr-start" name="starts_on" value="{{ $values['starts_on'] }}" {!! $problems->attributes('tr-start') !!}>@include('books.partials.field-error', ['id' => 'tr-start'])</div>
            </div>
            <p><time datetime="{{ $today }}">{{ Figures::words($today) }}</time>: @if ($now !== null)the rate in force today is <span class="rate">{{ InvoiceArithmetic::percent((int) $now->rate_millionths) }}%</span>. An invoice issued on or after the new rate's start date will be worked out at the new rate.@else no rate is in force today.@endif</p>
            <div class="cluster form-actions"><button type="submit" class="button primary">Add the rate</button><a class="button secondary" href="{{ route('sales.tax') }}">Cancel</a></div>
        </form>
        @if ($rates !== [])
            <section class="panel" aria-labelledby="tr-now">
                <div class="panel-heading"><div><p class="eyebrow">Rates now</p><h2 id="tr-now">Sales tax rates</h2></div></div>
                @include('invoicing.tax.partials.rates', ['rates' => $rates, 'removing' => false])
            </section>
        @endif
    </div>
@endsection
