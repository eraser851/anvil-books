@extends('anvil-ui::layouts.app')

{{--
    Record a vendor credit (VendorCreditsController@create and @store; mockups/books-0.11: BM296
    vendor-credit-form, BM297 vendor-credit-over), and the copy "Void and copy" opens.
      form           App\Http\Bills\CreditForm: what is drawn in the fields
      placed         payment, lines, left (cents), unread: how much of the credit the lines place
      problems       App\Http\Books\Problems
      chart          every account, by id
      lineAccounts   groups of the accounts a line may name
      vendors        list of [id, name]
      vendorHelp     what choosing the vendor fills, or null
      bills          list of [id, words]: the vendor's bills a credit may be for
      credited       bill, credits, credited_minor, room_minor of the bill chosen; or null
      startDate      the start date for bills, or null
      closedThrough  the lock date, or null
      copied         the voided credit this one corrects (App\Http\Bills\BillPages::copied()), or null
--}}

@use('App\Http\Bills\BillLinks')
@use('App\Http\Sales\Settling')

@section('title', 'Record a vendor credit')
@section('eyebrow', 'Bills')
@section('heading', 'Record a vendor credit')

@section('content')
    <p class="page-lead">A <span class="term">vendor credit</span> is money a vendor takes off what you owe: parts returned, a price lowered, a rebate. No money moves.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The credit wasn\'t recorded.'])
        @include('expenses.bills.start-note')
        @include('expenses.bills.partials.copied', ['noun' => 'credit', 'page' => 'expenses.bills.credits.show'])
        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Credits dated after it can be recorded.'])

        <form method="post" action="{{ route('expenses.bills.credits.store') }}" class="panel" novalidate aria-label="Vendor credit">
            @csrf
            {{-- Enter in a field updates the totals: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="key" value="{{ $form->typed->key }}">
            <input type="hidden" name="vendor_shown" value="{{ $form->typed->vendorShown }}">
            <input type="hidden" name="filled" value="{{ $form->typed->filled }}">
            @if ($form->typed->copiedFrom !== null)
                <input type="hidden" name="copied_from" value="{{ $form->typed->copiedFrom }}">
            @endif

            <div class="doc-head">
                <div class="field span-2"><label for="c-vendor">Vendor</label><select id="c-vendor" name="vendor" {!! $vendorHelp === null ? $problems->attributes('c-vendor') : $problems->attributesWithHelp('c-vendor') !!}>
                    <option value="">Choose a vendor</option>
                    @foreach ($vendors as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form->typed->vendor)>{{ $label }}</option>
                    @endforeach
                </select>@if ($vendorHelp !== null)<p class="help" id="c-vendor-help">{{ $vendorHelp }}</p>@endif @include('books.partials.field-error', ['id' => 'c-vendor'])</div>
                <div class="field"><label for="c-number">The vendor's number</label><input id="c-number" name="number" autocomplete="off" maxlength="{{ App\Bills\BillForms::NUMBER_LIMIT }}" value="{{ $form->number }}" {!! $problems->attributesWithHelp('c-number') !!}><p class="help" id="c-number-help">As printed on the credit.</p>@include('books.partials.field-error', ['id' => 'c-number'])</div>
                <div class="field"><label for="c-date">Credit date</label><input type="date" id="c-date" name="date" value="{{ $form->typed->date }}" {!! $problems->attributes('c-date') !!}>@include('books.partials.field-error', ['id' => 'c-date'])</div>
                <div class="field span-2"><label for="c-bill">The bill it is for</label><select id="c-bill" name="bill" {!! $problems->attributesWithHelp('c-bill') !!}>
                    <option value="">None: a credit on its own</option>
                    @foreach ($bills as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form->bill)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="c-bill-help">@if (($credited['credits'] ?? []) !== [])@foreach ($credited['credits'] as $credit)<a class="entry-no" href="{{ BillLinks::to($credit) }}">{{ $credit->label() }}</a>{{ $loop->last ? '' : ($loop->remaining === 1 ? ' and ' : ', ') }}@endforeach already took {{ Settling::words($credited['credited_minor']) }} off this bill.@else It is applied to this bill at once, up to what is owed on it. Anything over is kept as credit.@endif</p>@include('books.partials.field-error', ['id' => 'c-bill'])</div>
                <div class="field"><label for="c-amount">Amount</label><input class="amount-in" id="c-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->typed->amount }}" {!! $problems->attributes('c-amount') !!}>@include('books.partials.field-error', ['id' => 'c-amount'])</div>
                <div class="field span-2"><label for="c-memo">Memo</label><textarea id="c-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('c-memo') !!}>{{ $form->typed->memo }}</textarea>@include('books.partials.field-error', ['id' => 'c-memo'])</div>
            </div>

            <h2 class="field-label">What it takes off</h2>
            @include('expenses.partials.lines', ['form' => $form->typed, 'caption' => 'The credit\'s lines: what it takes off'])
            @include('expenses.partials.placed', ['amount' => 'Credit', 'button' => 'Record the credit'])

            @if ($copied !== null && $copied['receipts'] !== [])
                <fieldset class="kept-receipts">
                    <legend>Receipts of {{ $copied['label'] }} to keep with the copy too</legend>
                    @foreach ($copied['receipts'] as $receipt)
                        <label class="choice"><input type="checkbox" name="keep[]" value="{{ $receipt->id }}" @checked(in_array($receipt->id, $form->typed->kept, true))> <span>{{ $receipt->name }}</span></label>
                    @endforeach
                    <p class="help">{{ $copied['label'] }} keeps its own receipts either way.</p>
                </fieldset>
            @endif

            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="action" value="record">Record the credit</button>
                <a class="button secondary" href="{{ $copied !== null ? route('expenses.bills.credits.show', $copied['id']) : route('expenses.bills') }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is. Its receipts are chosen there, on the last step.</p>
        </form>
    </div>
@endsection
