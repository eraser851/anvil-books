@extends('anvil-ui::layouts.app')

{{--
    An item's form (ItemsController; mockups/books-0.7, item-form), with retiring and bringing back.
      item      App\Models\Item, or null for a new item
      values    name, price, description, account, taxable: as typed
      problems  App\Http\Books\Problems
      accounts  the income accounts to choose from: [id, label]
--}}

@php
    $heading = $item === null ? 'Add an item' : $item->name;
    $action = $item === null ? route('sales.items.store') : route('sales.items.update', $item);
@endphp

@section('title', $heading)
@section('eyebrow', 'Item')
@section('heading', $heading)

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @include('books.partials.problems', ['title' => 'The item wasn\'t saved.'])

        <form method="post" action="{{ $action }}" class="panel" novalidate aria-label="The item">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="it-name">Name</label><input id="it-name" name="name" maxlength="120" value="{{ $values['name'] }}" {!! $problems->attributes('it-name') !!}>@include('books.partials.field-error', ['id' => 'it-name'])</div>
                <div class="field"><label for="it-price">Unit price</label><input class="amount-in" id="it-price" name="unit_price" inputmode="decimal" autocomplete="off" value="{{ $values['price'] }}" {!! $problems->attributesWithHelp('it-price') !!}><p class="help" id="it-price-help">Empty or 0.00: priced on each line.</p>@include('books.partials.field-error', ['id' => 'it-price'])</div>
                <div class="field span-all"><label for="it-desc">Description</label><textarea id="it-desc" name="description" rows="2" {!! $problems->attributesWithHelp('it-desc') !!}>{{ $values['description'] }}</textarea><p class="help" id="it-desc-help">Put on the line when the item is chosen; the line can still be changed.</p>@include('books.partials.field-error', ['id' => 'it-desc'])</div>
                <div class="field"><label for="it-account">Income account</label><select id="it-account" name="account" {!! $problems->attributes('it-account') !!}>
                    @if ($values['account'] === '')
                        <option value="" selected>Choose an income account</option>
                    @endif
                    @foreach ($accounts as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $values['account'])>{{ $label }}</option>
                    @endforeach
                </select>@include('books.partials.field-error', ['id' => 'it-account'])</div>
                <fieldset class="field"><legend class="field-label">Sales tax</legend><label class="choice"><input type="checkbox" id="it-taxable" name="taxable" value="1" @checked($values['taxable'])> Taxable</label></fieldset>
            </div>
            <div class="cluster form-actions"><button type="submit" class="button primary">Save</button><a class="button secondary" href="{{ route('sales.items') }}">Cancel</a></div>
        </form>

        @if ($item !== null)
            <section class="panel" aria-labelledby="it-retire">
                @if ($item->retired_at === null)
                    <div class="panel-heading"><div><p class="eyebrow">Retiring</p><h2 id="it-retire">Retire this item</h2></div></div>
                    <p>A retired item is not offered for new lines. Invoices that used it keep their own copy of the line.</p>
                    <form method="post" action="{{ route('sales.items.retire', $item) }}" class="cluster">@csrf<button type="submit" class="button secondary">Retire {{ $item->name }}</button></form>
                @else
                    <div class="panel-heading"><div><p class="eyebrow">Retired</p><h2 id="it-retire">Bring this item back</h2></div></div>
                    <p>{{ $item->name }} is retired: it is not offered for new lines. Bring it back to offer it again.</p>
                    <form method="post" action="{{ route('sales.items.restore', $item) }}" class="cluster">@csrf<button type="submit" class="button secondary">Bring {{ $item->name }} back</button></form>
                @endif
            </section>
        @endif
    </div>
@endsection
