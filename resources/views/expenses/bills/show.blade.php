@extends('anvil-ui::layouts.app')

{{--
    A bill's own page (App\Http\Bills\BillPages; mockups/books-0.11: BM280 bill-open, BM281
    bill-part-paid, BM282 bill-paid, BM283 bill-void, BM284 bill-carried-in, BM315 on a phone).
      document           App\Models\VendorBill, with its vendor
      on                 the date the figures are of
      figures            total, owed, status (App\Bills\Payables)
      lines              its lines, with their accounts; none on a carried-in bill
      entry              the entry it posted, or null (carried in)
      settled            what was put on it and taken off, by date (App\Bills\BillReading)
      creditsBeside      the credits recorded for it that the table does not show whole
      void               date, reason, entry, row; or null
      laterVoid          what a void after closed books does where, or null
      voidedBy           the name of who voided it, or null
      copied_from, copies  the voided bill it corrects; the bills that correct it
      recordedBy         the name of who recorded it, or null
      inClosedBooks      whether its date is in closed books
      receipts           App\Http\Expenses\DocumentPages: the receipts panel
      actions            what can happen next, and why not (App\Bills\BillReading)
      problems           App\Http\Books\Problems: a receipt that wasn't added
      news               what was just recorded (invoicing.partials.news), or null
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Bills\BillLinks')
@use('App\Http\Bills\BillWords')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = $document->label();
    $key = $document->id;
    $carriedIn = $document->isCarriedIn();
    $date = Dates::plain((string) $document->bill_date);
    $due = Dates::plain((string) $document->due_date);
    $recordedOn = Clock::local($document->recorded_at)->format('Y-m-d');
    $sentence = static fn (string $text): string => preg_match('/[.!?]$/', rtrim($text)) === 1 ? rtrim($text) : rtrim($text).'.';
@endphp

@section('title', $name)
@section('eyebrow', 'Bill')
@section('heading', $name)
@section('actions')
    <div class="chips">
        <span class="chip {{ BillWords::CHIPS[$figures['status']] }}">{{ $figures['status_label'] }}</span>
        @if ($void !== null)<span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a></span>@endif
        @if ($carriedIn)<span class="chip">Carried in</span>@elseif ($inClosedBooks)<span class="chip">In closed books</span>@endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The receipt wasn\'t added.'])
        @include('invoicing.partials.news')
        @include('expenses.partials.receipt-news')
        @if ($void !== null)
            <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $void['date'] }}">{{ Figures::words($void['date']) }}</time>@if ($voidedBy !== null) by {{ $voidedBy }},@endif with <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a>:</strong> {{ $sentence($void['reason']) }} {{ $name }} keeps its number; it counts nothing.@if ($laterVoid !== null) Its date is in closed books, so the void is dated in open books: {{ $laterVoid }}@endif @foreach ($copies as $copy) It was copied to <a class="entry-no" href="{{ route('expenses.bills.show', $copy) }}">{{ $copy->label() }}</a>.@endforeach</div>
        @endif
        @if ($copied_from !== null)
            @php($copiedDate = Dates::plain((string) $copied_from->bill_date))
            <div class="notice info" role="status"><strong>A copy.</strong> Made by "Void and copy" from <a class="entry-no" href="{{ route('expenses.bills.show', $copied_from) }}">{{ $copied_from->label() }}</a>, which is void.@if ($copiedDate === $date) It kept that bill's date, <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>.@else That bill was dated <time datetime="{{ $copiedDate }}">{{ Figures::words($copiedDate) }}</time>.@endif</div>
        @endif

        <section class="panel" aria-labelledby="facts-{{ $key }}">
            <h2 id="facts-{{ $key }}" class="visually-hidden">About {{ $name }}</h2>
            <dl class="entry-facts">
                <div><dt>Vendor</dt><dd><a href="{{ route('expenses.vendors.show', $document->contact) }}">{{ $document->contact->name }}</a></dd></div>
                @if ($document->number !== null)<div><dt>The vendor's number</dt><dd>{{ $document->number }}</dd></div>@endif
                <div><dt>Bill date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>Due date</dt><dd><time datetime="{{ $due }}">{{ Figures::words($due) }}</time></dd></div>
                @if ($document->memo !== null)<div><dt>Memo</dt><dd>{{ $document->memo }}</dd></div>@endif
                @if ($entry !== null)<div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a></dd></div>@endif
                @include('recurring.partials.made-from')
                <div><dt>{{ $carriedIn ? 'Carried in' : 'Recorded' }}</dt><dd><time datetime="{{ $recordedOn }}">{{ Figures::words($recordedOn) }}</time>@if ($recordedBy !== null) by {{ $recordedBy }}@endif</dd></div>
                @if ($copied_from !== null)<div><dt>Copied from</dt><dd><a class="entry-no" href="{{ route('expenses.bills.show', $copied_from) }}">{{ $copied_from->label() }}</a></dd></div>@endif
                @if ($copies !== [])<div><dt>Copied to</dt><dd>@foreach ($copies as $copy)<a class="entry-no" href="{{ route('expenses.bills.show', $copy) }}">{{ $copy->label() }}</a>@if (! $loop->last), @endif @endforeach</dd></div>@endif
            </dl>
            @if ($lines !== [])
                <table class="amount-table rtable">
                    <caption class="visually-hidden">The lines of {{ $name }}</caption>
                    <thead><tr><th scope="col">Account</th><th scope="col">Line memo</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            @php($kind = ExpenseWords::lineKind($line->account))
                            <tr><td class="lead"><span class="code">{{ $line->account->code }}</span> {{ $line->account->name }}@if ($kind !== null)@include('expenses.partials.line-kind', ['words' => $kind])@endif</td><td class="full" data-label="Line memo">{{ $line->memo }}</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($line->amount_minor) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full">Total</td><td class="hide-phone"></td><td class="num main-amount" data-label="Amount">{{ Settling::plain($document->total_minor) }}</td></tr></tfoot>
                </table>
            @endif
            <dl class="figure-rows doc-totals">
                @if ($carriedIn)<div class="total-fig"><dt>Amount carried in</dt><dd>{{ Settling::plain($document->total_minor) }}</dd></div>@endif
                <div class="total-fig"><dt>Owed on <time datetime="{{ $on }}">{{ Figures::words($on) }}</time></dt><dd>{{ Settling::plain($figures['owed_minor']) }}</dd></div>
            </dl>
            <p class="final-line">{{ Icon::svg('lock') }}<span>{{ $carriedIn ? 'A carried-in bill is from before the start date: it posted nothing here, because payables already held it, has no lines in Anvil Books, and is never changed.' : 'Recorded documents are final: nothing changes them. A mistake is corrected by a void, or by "Void and copy".' }}</span></p>
        </section>

        @if ($void === null || $settled !== [] || $creditsBeside !== [])
            <section class="panel" aria-labelledby="paid-{{ $key }}">
                <div class="panel-heading"><div><h2 id="paid-{{ $key }}">Paid and credited</h2></div></div>
                @if ($settled === [])
                    <p>Nothing paid or credited yet.</p>
                @else
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">What has paid or credited {{ $name }}</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">What</th><th scope="col" class="num">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($settled as $row)
                                <tr><td data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td><td class="lead"><a class="entry-no" href="{{ BillLinks::source($row['from_type'], $row['from_id']) }}">{{ $row['label'] }}</a>@if ($row['amount']->isNegative()), taken off{{ (string) $row['reason'] === '' ? '' : ": {$row['reason']}" }}@elseif ($row['words'] !== ''), {{ $row['words'] }}@endif</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($row['amount']->minor()) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if (in_array(true, array_map(static fn (array $row): bool => $row['amount']->isNegative(), $settled), true))
                        <p class="sign-rule">A minus was taken off {{ $name }}: it is owed again from that date.</p>
                    @endif
                @endif
                @foreach ($creditsBeside as $credit)
                    <p class="sign-rule"><a class="entry-no" href="{{ BillLinks::to($credit['document']) }}">{{ $credit['document']->label() }}</a>, of <time datetime="{{ $credit['date'] }}">{{ Figures::words($credit['date']) }}</time>, for {{ Settling::words($credit['amount']->minor()) }}, was recorded for {{ $name }}@if ($credit['void_date'] !== null) and voided on <time datetime="{{ $credit['void_date'] }}">{{ Figures::words($credit['void_date']) }}</time>@endif.</p>
                @endforeach
            </section>
        @endif

        @can('record-expenses')
            @if ($void === null)
                <section class="panel" aria-labelledby="act-{{ $key }}">
                    <div class="panel-heading"><div><h2 id="act-{{ $key }}">Paying, crediting, correcting</h2></div></div>
                    <div class="doc-actions">
                        <div>
                            <div class="cluster">@if ($actions['record_payment']['allowed'])<a class="button primary" href="{{ route('expenses.bills.payments.create', ['bill' => $document->id]) }}">Record a payment</a>@else<span class="action-off">Not available now</span>@endif</div>
                            <div class="action-words"><p>One payment can pay this and other bills of the same vendor, in whole or in part.</p>@if (! $actions['record_payment']['allowed'])<p class="disabled-note">A payment is not available: @include('bank.partials.refusals', ['refusals' => $actions['record_payment']['refusals'], 'entryId' => null])</p>@endif</div>
                        </div>
                        <div>
                            <div class="cluster">@if ($actions['record_credit']['allowed'])<a class="button secondary" href="{{ route('expenses.bills.credits.create', ['bill' => $document->id]) }}">Record a vendor credit</a>@else<span class="action-off">Not available now</span>@endif</div>
                            <div class="action-words"><p>For money the vendor takes off: parts returned, a price lowered. It lowers what is owed on this bill.</p>@if (! $actions['record_credit']['allowed'])<p class="disabled-note">A credit is not available: @include('bank.partials.refusals', ['refusals' => $actions['record_credit']['refusals'], 'entryId' => null])</p>@endif</div>
                        </div>
                        @include('expenses.bills.partials.take-off', ['words' => 'For an amount put on the wrong bill. This bill is owed it again, and it is left as credit with the vendor: nothing posts.'])
                        @if (! $carriedIn)
                        @include('recurring.partials.repeat', ['kind' => 'bill', 'id' => $document->id, 'words' => "For a bill that comes again. It opens a new schedule filled from {$name}: you say how often and from when. {$name} does not change."])
                        @include('expenses.partials.void-action', [
                            'words' => 'For a mistake: a wrong account, amount, vendor or date. A void turns its entry around, dated in open books; the bill keeps its number. "Void and copy" then opens the form filled from it.',
                            'void' => route('expenses.bills.void', $document),
                            'copy' => route('expenses.bills.void', ['bill' => $document->id, 'copy' => 1]),
                            'voidRefusals' => $actions['void']['refusals'],
                            'documents' => true,
                        ])
                        @endif
                    </div>
                </section>
            @endif
        @endcan

        @if (! $carriedIn || $receipts['kept'] !== [] || $receipts['taken_off'] !== [] || $problems->any())
            @include('expenses.partials.receipts')
        @endif
    </div>
@endsection
