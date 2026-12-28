@extends('anvil-ui::layouts.app')

{{--
    New bill (BillsController@create and @store; mockups/books-0.11: BM275 bill-form, BM276
    bill-form-same-number, BM277 bill-form-refused, BM278 bill-form-closed), and the copy "Void and
    copy" opens (as mockups/books-0.8, BM158).
      form           App\Http\Bills\BillForm: what is drawn in the fields
      placed         payment, lines, left (cents), unread: how much of the bill the lines place
      problems       App\Http\Books\Problems
      chart          every account, by id
      lineAccounts   groups of the accounts a line may name
      vendors        list of [id, name]
      vendorHelp     what choosing the vendor fills
      dueHelp        where the due date comes from
      same           the vendor's bill that has the number, when the form asks about it; or null
      startDate      the start date for bills, or null
      closedThrough  the lock date, or null
      copied         label, id, void_date, entry, note, receipts: the voided bill this one corrects, or null
      made           schedule, date, action: the schedule's date it is made for (recurring.partials.filled-from); not given otherwise
--}}

@use('App\Http\Books\Figures')

@section('title', 'New bill')
@section('eyebrow', 'Bills')
@section('heading', 'New bill')

@section('content')
    <p class="page-lead">A bill from a vendor, to be paid later. Recording it says what you owe; no money moves.</p>
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The bill wasn\'t recorded.'])
        @include('expenses.bills.start-note')

        @if ($copied !== null)
            <div class="notice info" role="status"><strong>Copied from <a class="entry-no" href="{{ route('expenses.bills.show', $copied['id']) }}">{{ $copied['label'] }}</a>,</strong> which was voided on <time datetime="{{ $copied['void_date'] }}">{{ Figures::words($copied['void_date']) }}</time> by <a class="entry-no" href="{{ route('journal.entry', $copied['entry']) }}">{{ $copied['entry']->number }}</a>. {{ $copied['note'] }}Change what was wrong, then record it: the copy is a new bill with a new number.</div>
        @endif

        @includeWhen(isset($made), 'recurring.partials.filled-from')

        @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'Bills dated after it can be recorded.'])

        <form method="post" action="{{ $made['action'] ?? route('expenses.bills.store') }}" class="panel" novalidate aria-label="Bill">
            @csrf
            {{-- Enter in a field updates the totals: the first button of a form is the one Enter presses. --}}
            <button type="submit" name="action" value="totals" hidden tabindex="-1">Update totals</button>
            <input type="hidden" name="key" value="{{ $form->typed->key }}">
            <input type="hidden" name="vendor_shown" value="{{ $form->typed->vendorShown }}">
            <input type="hidden" name="filled" value="{{ $form->typed->filled }}">
            <input type="hidden" name="due_filled" value="{{ $form->dueFilled }}">
            @if ($form->typed->copiedFrom !== null)
                <input type="hidden" name="copied_from" value="{{ $form->typed->copiedFrom }}">
            @endif

            <div class="doc-head">
                <div class="field span-2"><label for="b-vendor">Vendor</label><select id="b-vendor" name="vendor" {!! $problems->attributesWithHelp('b-vendor') !!}>
                    <option value="">Choose a vendor</option>
                    @foreach ($vendors as [$id, $label])
                        <option value="{{ $id }}" @selected((string) $id === $form->typed->vendor)>{{ $label }}</option>
                    @endforeach
                </select><p class="help" id="b-vendor-help">{{ $vendorHelp }}</p>@include('books.partials.field-error', ['id' => 'b-vendor'])</div>
                <div class="field"><label for="b-number">The vendor's number</label><input id="b-number" name="number" autocomplete="off" maxlength="{{ App\Bills\BillForms::NUMBER_LIMIT }}" value="{{ $form->number }}" {!! $problems->attributesWithHelp('b-number') !!}><p class="help" id="b-number-help">As printed on the bill.</p>@include('books.partials.field-error', ['id' => 'b-number'])</div>
                <div class="field"><label for="b-amount">Amount</label><input class="amount-in" id="b-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ $form->typed->amount }}" {!! $problems->attributes('b-amount') !!}>@include('books.partials.field-error', ['id' => 'b-amount'])</div>
                <div class="field"><label for="b-date">Bill date</label><input type="date" id="b-date" name="date" value="{{ $form->typed->date }}" {!! $problems->attributesWithHelp('b-date') !!}><p class="help" id="b-date-help">As printed on the bill.</p>@include('books.partials.field-error', ['id' => 'b-date'])</div>
                <div class="field"><label for="b-due">Due date</label><input type="date" id="b-due" name="due" value="{{ $form->due }}" {!! $problems->attributesWithHelp('b-due') !!}><p class="help" id="b-due-help">{{ $dueHelp }}</p>@include('books.partials.field-error', ['id' => 'b-due'])</div>
                <div class="field span-2"><label for="b-memo">Memo</label><textarea id="b-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('b-memo') !!}>{{ $form->typed->memo }}</textarea>@include('books.partials.field-error', ['id' => 'b-memo'])</div>
            </div>
            @if ($same !== null)
                @include('expenses.bills.another', ['id' => 'b-another', 'ticked' => $form->isAnotherThan($same)])
            @endif

            <h2 class="field-label">What it is for</h2>
            @include('expenses.partials.lines', ['form' => $form->typed, 'caption' => 'The bill\'s lines: what it is for'])
            @include('expenses.partials.placed', ['amount' => 'Bill', 'button' => 'Record the bill'])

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
                <button type="submit" class="button primary" name="action" value="record">Record the bill</button>
                <a class="button secondary" href="{{ $copied !== null ? route('expenses.bills.show', $copied['id']) : route(isset($made) ? 'recurring' : 'expenses.bills') }}">Cancel</a>
            </div>
            <p class="help">Next, one question says what will be recorded, before anything is. Its receipts are chosen there, on the last step.</p>
        </form>

        <section class="panel" aria-labelledby="b-words">
            <div class="panel-heading"><div><h2 id="b-words">Lines and accounts</h2></div></div>
            <ul class="defs">
                <li><strong>A line</strong> is an account and an amount. One line is the whole bill; "Add a line" splits it. A line may be a minus, for a discount on the bill, but never $0.00, and the bill stays above $0.00.</li>
                <li><strong>An account that is not an expense</strong>, such as a tool bought, is allowed, and the line says so: it does not lower profit.</li>
                <li>Something you paid for on the spot is an <a href="{{ route('expenses.create') }}">expense</a>.</li>
                <li>Money a vendor takes off a bill is a <a href="{{ route('expenses.bills.credits.create') }}">vendor credit</a>.</li>
            </ul>
        </section>
    </div>
@endsection
