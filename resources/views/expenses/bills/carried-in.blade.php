@extends('anvil-ui::layouts.app')

{{--
    Settings › Bills › Carried-in bills (CarriedInBillsController; mockups/books-0.11: BM307
    carried-in-first, BM308 carried-in-bills).
      values     vendor, number, date, due, amount, memo, another, key: as typed
      problems   App\Http\Books\Problems
      credit     whether the refused form was a credit
      same       the vendor's bill that has the number, when the form asks about it; or null
      startDate  the start date for bills, or null
      on         the day the check is made on (the day before the start), or null
      rows       the check: contact_id => name, net, payables, difference (cents)
      matches    whether every vendor matches
      bills      the carried-in bills; credits the carried-in credits
      vendors    list of [id, name]
      payables   the payables account, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $account = $payables === null ? 'accounts payable' : ExpenseWords::account($payables);
    $first = $bills->isEmpty() && $credits->isEmpty();
@endphp

@section('title', 'Carried-in bills')
@section('eyebrow', 'Settings')
@section('heading', 'Carried-in bills')

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @include('books.partials.problems', ['title' => $credit ? 'The credit wasn\'t carried in.' : 'The bill wasn\'t carried in.'])

        @if ($startDate === null)
            <div class="notice info" role="status"><strong>Bills have no start date yet.</strong> Carried-in bills are the bills and credits still open the day before it, so set it first: <a href="{{ route('bills-settings.edit') }}">Settings, Bills</a>.</div>
        @else
            @if ($first)
                <div class="notice info" role="status"><strong>What a carried-in bill is.</strong> A bill or a credit from before <time datetime="{{ $startDate }}">{{ Figures::words($startDate) }}</time>, the day you start recording bills here, that is still open. You enter what is still owed on it, so it can be paid and aged. It posts nothing: {{ $account }} already holds it.</div>
            @endif
            @if ($matches)
                <div class="notice success" role="status"><strong>Every vendor matches.</strong> On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>, carried-in bills equal payables for each vendor.</div>
            @else
                <div class="notice warning" role="status"><strong>Carried-in bills don't yet match payables.</strong> On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>, the day before the start, each vendor's carried-in bills less their carried-in credits should equal what {{ $account }} holds for them. The difference is shown for each vendor until it is zero.</div>
            @endif

            <form method="post" action="{{ route('bills-settings.carry-in.store') }}" class="panel" novalidate aria-labelledby="ci-add">
                @csrf
                <input type="hidden" name="key" value="{{ $values['key'] }}">
                <div class="panel-heading"><div><h2 id="ci-add">Add a carried-in bill</h2></div></div>
                <div class="doc-head">
                    <div class="field span-2"><label for="ci-vendor">Vendor</label><select id="ci-vendor" name="vendor" {!! $problems->attributes('ci-vendor') !!}>
                        <option value="">Choose a vendor</option>
                        @foreach ($vendors as [$id, $label])
                            <option value="{{ $id }}" @selected((string) $id === $values['vendor'])>{{ $label }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => 'ci-vendor'])</div>
                    <div class="field"><label for="ci-number">The vendor's number</label><input id="ci-number" name="number" autocomplete="off" maxlength="{{ App\Bills\BillForms::NUMBER_LIMIT }}" value="{{ $values['number'] }}" {!! $problems->attributesWithHelp('ci-number') !!}><p class="help" id="ci-number-help">As printed on the bill.</p>@include('books.partials.field-error', ['id' => 'ci-number'])</div>
                    <div class="field"><label for="ci-date">Bill date</label><input type="date" id="ci-date" name="date" value="{{ $values['date'] }}" {!! $problems->attributesWithHelp('ci-date') !!}><p class="help" id="ci-date-help">On or before {{ Figures::words($on) }}.</p>@include('books.partials.field-error', ['id' => 'ci-date'])</div>
                    <div class="field"><label for="ci-due">Due date</label><input type="date" id="ci-due" name="due" value="{{ $values['due'] }}" {!! $problems->attributesWithHelp('ci-due') !!}><p class="help" id="ci-due-help">Not needed for a credit.</p>@include('books.partials.field-error', ['id' => 'ci-due'])</div>
                    <div class="field"><label for="ci-amount">Amount still owed</label><input class="amount-in" id="ci-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $values['amount'] }}" {!! $problems->attributesWithHelp('ci-amount') !!}><p class="help" id="ci-amount-help">For a credit, what you can still use.</p>@include('books.partials.field-error', ['id' => 'ci-amount'])</div>
                    <div class="field span-2"><label for="ci-memo">Memo</label><textarea id="ci-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('ci-memo') !!}>{{ $values['memo'] }}</textarea>@include('books.partials.field-error', ['id' => 'ci-memo'])</div>
                </div>
                @if ($same !== null)
                    @include('expenses.bills.another', ['id' => 'ci-another', 'ticked' => $values['another'] === (string) $same->id])
                @endif
                <div class="cluster form-actions"><button type="submit" class="button primary">Add the bill</button><button type="submit" class="button secondary" name="kind" value="credit">Add a credit instead</button></div>
            </form>

            @if (! $first)
                <section class="panel" aria-labelledby="ci-list">
                    <div class="panel-heading"><div><p class="eyebrow">{{ $bills->count() }} entered</p><h2 id="ci-list">Carried-in bills</h2></div></div>
                    @if ($bills->isEmpty())
                        <p>None yet.</p>
                    @else
                        <table class="amount-table rtable">
                            <caption class="visually-hidden">Carried-in bills</caption>
                            <thead><tr><th scope="col">Bill</th><th scope="col">Vendor</th><th scope="col">Bill date</th><th scope="col">Due</th><th scope="col" class="num">Still owed</th></tr></thead>
                            <tbody>
                                @foreach ($bills as $bill)
                                    @php
                                        [$dated, $due] = [Dates::plain((string) $bill->bill_date), Dates::plain((string) $bill->due_date)];
                                    @endphp
                                    <tr><td class="lead"><a class="entry-no" href="{{ route('expenses.bills.show', $bill) }}">{{ $bill->label() }}</a>@if ($bill->number !== null) <span class="doc-ref">{{ $bill->number }}</span>@endif</td><td data-label="Vendor">{{ $bill->contact->name }}</td><td data-label="Bill date"><time datetime="{{ $dated }}">{{ Figures::short($dated) }}</time></td><td data-label="Due"><time datetime="{{ $due }}">{{ Figures::short($due) }}</time></td><td class="num main-amount" data-label="Still owed">{{ Settling::plain($bill->total_minor) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                    @if ($credits->isEmpty())
                        <p class="sign-rule">Carried-in credits: none.</p>
                    @else
                        <table class="amount-table rtable">
                            <caption>Carried-in credits</caption>
                            <thead><tr><th scope="col">Credit</th><th scope="col">Vendor</th><th scope="col">Date</th><th scope="col">Memo</th><th scope="col" class="num">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($credits as $note)
                                    @php($dated = Dates::plain((string) $note->credit_date))
                                    <tr><td class="lead"><a class="entry-no" href="{{ route('expenses.bills.credits.show', $note) }}">{{ $note->label() }}</a>@if ($note->number !== null) <span class="doc-ref">{{ $note->number }}</span>@endif</td><td data-label="Vendor">{{ $note->contact->name }}</td><td data-label="Date"><time datetime="{{ $dated }}">{{ Figures::short($dated) }}</time></td><td class="full" data-label="Memo">{{ $note->memo }}</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($note->total_minor) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </section>
            @endif

            @if ($rows !== [])
                <section class="panel" aria-labelledby="ci-check">
                    <div class="panel-heading"><div><p class="eyebrow">On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time></p><h2 id="ci-check">The check against payables</h2></div></div>
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Carried-in bills against payables by vendor</caption>
                        <thead><tr><th scope="col">Vendor</th><th scope="col" class="num">Carried in</th><th scope="col" class="num">Payables</th><th scope="col" class="num">Difference</th><th scope="col">Check</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr @if ($row['difference'] !== 0) class="bad" @endif><td class="lead">{{ $row['name'] }}</td><td class="num" data-label="Carried in">{{ Settling::plain($row['net']) }}</td><td class="num" data-label="Payables">{{ Settling::plain($row['payables']) }}</td><td class="num" data-label="Difference">{{ Settling::plain($row['difference']) }}</td><td data-label="Check">@if ($row['difference'] === 0)<span class="chip ok">Matches</span>@else<span class="chip off">Differs</span>@endif</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="sign-rule">A vendor with nothing carried in and nothing on payables is left out. A difference above zero: payables hold more, so a bill is still to be carried in; below zero, less.</p>
                </section>
            @endif
        @endif
    </div>
@endsection
