@extends('anvil-ui::layouts.app')

{{--
    Use a credit (CreditUsesController@create and @store; mockups/books-0.11, BM300 use-credit).
      form           App\Http\Bills\UseForm: what is drawn in the fields
      problems       App\Http\Books\Problems
      contact        the vendor chosen, or null
      held           what it holds on the date, the oldest first: source, left; credit: their sum
      open           the vendor's open bills on the date, the oldest due first: bill, owed
      vendors        list of [id, name]
      startDate      the start date for bills, or null
      closedThrough  the lock date, or null
--}}

@use('App\Bills\BillSettlements')
@use('App\Http\Bills\BillLinks')
@use('App\Http\Books\Figures')
@use('App\Http\Books\Problems')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $dated = Dates::isDate($form->date);
    // What is still owed on the last bill something is put on, after it.
    $after = null;

    foreach ($open as $row) {
        $typed = (int) Settling::amount($form->rows[$row['bill']->id] ?? '', new Problems, '', '');
        $after = $typed > 0 && $typed < $row['owed'] ? Settling::words($row['owed'] - $typed)." of {$row['bill']->label()} is still owed after it." : $after;
    }
@endphp

@section('title', 'Use a credit')
@section('eyebrow', 'Bills')
@section('heading', 'Use a credit')

@section('content')
    @if ($contact !== null && $dated && $credit === 0 && ! $problems->any())
        <section class="panel empty-state" aria-label="No credit to use">
            <p><strong>No credit to use</strong></p>
            <p>{{ $contact->name }} holds nothing of yours on {{ Figures::words($form->date) }}. A credit comes from a payment of more than its bills, or from a vendor credit larger than what was owed.</p>
            <div class="cluster"><a class="button primary" href="{{ route('expenses.bills.credits.create', ['vendor' => $contact->id]) }}">Record a vendor credit</a><a class="button secondary" href="{{ route('expenses.vendors.show', $contact) }}">Back to the vendor</a></div>
        </section>
    @elseif ($contact !== null && $dated && $open === [] && ! $problems->any())
        <section class="panel empty-state" aria-label="No open bill">
            <p><strong>No open bill</strong></p>
            <p>{{ $contact->name }} is owed nothing on {{ Figures::words($form->date) }}. It holds {{ Settling::words($credit) }} of yours: that can pay a later bill, or be paid back to you.</p>
            <div class="cluster"><a class="button primary" href="{{ route('expenses.bills.refunds.create', ['vendor' => $contact->id]) }}">Record a refund of it</a><a class="button secondary" href="{{ route('expenses.vendors.show', $contact) }}">Back to the vendor</a></div>
        </section>
    @else
        <p class="page-lead">Use what a vendor holds of yours to pay open bills. Nothing posts: payables went down when the payment or the credit was recorded.</p>
        <div class="stack-lg">
            @include('books.partials.problems', ['title' => 'The credit wasn\'t used.'])
            @include('expenses.bills.start-note')
            @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'A credit is used after it.'])

            <form method="post" action="{{ route('expenses.bills.credits.use.store') }}" class="panel" novalidate aria-label="Use a credit">
                @csrf
                {{-- Enter in a field draws the form again: the first button of a form is the one Enter presses. --}}
                <button type="submit" name="action" value="update" hidden tabindex="-1">Update</button>
                <input type="hidden" name="key" value="{{ $form->key }}">
                <input type="hidden" name="shown_vendor" value="{{ $form->shownVendor }}">
                <input type="hidden" name="shown_date" value="{{ $form->shownDate }}">
                @foreach ($form->filled as $id => $amount)
                    <input type="hidden" name="filled[{{ $id }}]" value="{{ $amount }}">
                @endforeach
                <div class="form-grid">
                    <div class="field"><label for="u-vendor">Vendor</label><select id="u-vendor" name="vendor" {!! $problems->attributes('u-vendor') !!}>
                        <option value="">Choose a vendor</option>
                        @foreach ($vendors as [$id, $label])
                            <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $label }}</option>
                        @endforeach
                    </select>@include('books.partials.field-error', ['id' => 'u-vendor'])</div>
                    <div class="field"><label for="u-date">Date</label><input type="date" id="u-date" name="date" value="{{ $form->date }}" {!! $problems->attributesWithHelp('u-date') !!}><p class="help" id="u-date-help">On or after the bill's date and the credit's.</p>@include('books.partials.field-error', ['id' => 'u-date'])</div>
                </div>

                @if ($contact === null)
                    <div class="panel-inset"><p>Choose the vendor, then Update: what it holds of yours and its open bills are listed here.</p></div>
                @elseif ($dated)
                    <dl class="figure-rows">
                        @foreach ($held as $of)
                            @php($from = BillSettlements::dateOf($of['source']))
                            <div><dt>From <a class="entry-no" href="{{ BillLinks::to($of['source']) }}">{{ $of['source']->label() }}</a>, <time datetime="{{ $from }}">{{ Figures::short($from) }}</time></dt><dd>{{ Settling::plain($of['left']) }}</dd></div>
                        @endforeach
                        <div class="total-fig"><dt>Credit on <time datetime="{{ $form->date }}">{{ Figures::words($form->date) }}</time></dt><dd>{{ Settling::plain($credit) }}</dd></div>
                    </dl>
                    @if ($open !== [])
                        @include('expenses.bills.partials.open-bills', ['rows' => $form->rows, 'caption' => 'Open bills and the credit applied to each'])
                        <p class="help">The oldest credit is used first, and each use names the payment or vendor credit it came from.{{ $after === null ? '' : " {$after}" }}</p>
                    @else
                        <div class="panel-inset"><p>{{ $contact->name }} has no open bill on {{ Figures::words($form->date) }}.</p></div>
                    @endif
                @else
                    @foreach ($form->rows as $id => $typed)
                        <input type="hidden" name="apply[{{ $id }}]" value="{{ $typed }}">
                    @endforeach
                    <div class="panel-inset"><p>Give the date, then Update: the credit and the bills on it are listed here, with the amounts as typed.</p></div>
                @endif
                <div class="cluster form-actions">
                    <button type="submit" class="button primary" name="action" value="use">Use the credit</button>
                    <button type="submit" class="button secondary" name="action" value="update">Update</button>
                    <a class="button secondary" href="{{ $contact === null ? route('expenses.bills') : route('expenses.vendors.show', $contact) }}">Cancel</a>
                </div>
            </form>
        </div>
    @endif
@endsection
