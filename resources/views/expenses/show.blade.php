@extends('anvil-ui::layouts.app')

{{--
    An expense's own page (ExpensesController@show; mockups/books-0.8, BM146 to BM149), a vendor
    refund's (BM150) and a sales tax payment's (BM151).
      document                App\Models\Expense, with lines, contact, account
      entry                   the entry it posted
      void                    date, reason, entry, row; or null
      refunds                 list of document, date, void_date: the refunds that name it
      left_to_refund          what a refund naming it can still be up to (Money), or null
      refundedMinor           what the refunds that stand come to, in cents
      refunded                document, date, void_date: the expense a refund names, or null
      copied_from, copies     the voided expense it corrects; the expenses that correct it
      recordedBy              the name of who recorded it, or null
      receipts                App\Http\Expenses\DocumentPages: the receipts panel
      problems                App\Http\Books\Problems: a receipt that wasn't added
      voidRefusals            why it can't be voided now (empty when it can)
      news                    what was just recorded (invoicing.partials.news), or null
--}}

@use('Anvil\Core\Clock')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Models\Expense')

@php
    $name = $document->label();
    $key = $document->id;
    $isRefund = $document->kind === Expense::KIND_VENDOR_REFUND;
    $isExpense = $document->kind === Expense::KIND_EXPENSE;
    $date = Dates::plain((string) $document->expense_date);
    $recordedOn = Clock::local($document->recorded_at)->format('Y-m-d');
    $isTax = $document->kind === Expense::KIND_SALES_TAX_PAYMENT;
    $canRefund = $isExpense && $document->contact !== null && $left_to_refund?->isPositive() === true;
    $how = ExpenseWords::method($document->method, null);
    $sentence = static fn (string $text): string => preg_match('/[.!?]$/', rtrim($text)) === 1 ? rtrim($text) : rtrim($text).'.';
@endphp

@section('title', $name)
@section('eyebrow', $isRefund ? 'Vendor refund' : ucfirst(ExpenseWords::noun($document)))
@section('heading', $name)
@section('actions')
    <div class="chips">
        @if ($void !== null)
            <span class="chip off">Void</span>
            <span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a></span>
        @else
            @include('bank.partials.chip')
            @if ($refundedMinor > 0)<span class="chip accent">{{ $left_to_refund?->isZero() ? 'Refunded in full' : 'Refunded in part' }}</span>@endif
        @endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The receipt wasn\'t added.'])
        @include('invoicing.partials.news')
        @include('expenses.partials.receipt-news')
        @if ($void !== null)
            <div class="notice warning" role="status"><strong>Voided on <time datetime="{{ $void['date'] }}">{{ Figures::words($void['date']) }}</time> by <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a>:</strong> {{ $sentence($void['reason']) }} {{ $name }} keeps its number; it counts nothing.@foreach ($copies as $copy) It was copied to <a class="entry-no" href="{{ route('expenses.show', $copy['document']) }}">{{ $copy['document']->label() }}</a>.@endforeach</div>
        @endif
        @if ($copied_from !== null)
            <div class="notice info" role="status"><strong>A copy.</strong> Made by "Void and copy" from <a class="entry-no" href="{{ route('expenses.show', $copied_from['document']) }}">{{ $copied_from['document']->label() }}</a>, which is void.@if ($copied_from['date'] === $date) It kept that expense's date, <time datetime="{{ $date }}">{{ Figures::words($date) }}</time>.@else That expense was dated <time datetime="{{ $copied_from['date'] }}">{{ Figures::words($copied_from['date']) }}</time>.@endif</div>
        @endif

        <section class="panel" aria-labelledby="facts-{{ $key }}">
            <h2 id="facts-{{ $key }}" class="visually-hidden">About {{ $name }}</h2>
            <dl class="entry-facts">
                <div><dt>Date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                <div><dt>{{ $isRefund ? 'Paid into' : 'Paid from' }}</dt><dd>{{ ExpenseWords::account($document->account) }}</dd></div>
                <div><dt>{{ $isTax ? 'Tax agency' : 'Vendor' }}</dt><dd>@if ($document->contact === null)No vendor @else<a href="{{ route('expenses.vendors.show', $document->contact) }}">{{ $document->contact->name }}</a>@endif</dd></div>
                @if ($how !== '')<div><dt>Method</dt><dd>{{ $how }}</dd></div>@endif
                @if ($document->reference !== null)<div><dt>Reference</dt><dd>{{ $document->reference }}</dd></div>@endif
                <div><dt>Amount</dt><dd>{{ Settling::words($document->amount_minor) }}</dd></div>
                @if ($document->tax_from !== null && $document->tax_to !== null)<div><dt>Covers</dt><dd><time datetime="{{ Dates::plain((string) $document->tax_from) }}">{{ Figures::words(Dates::plain((string) $document->tax_from)) }}</time> to <time datetime="{{ Dates::plain((string) $document->tax_to) }}">{{ Figures::words(Dates::plain((string) $document->tax_to)) }}</time></dd></div>@endif
                @if ($document->memo !== null)<div><dt>Memo</dt><dd>{{ $document->memo }}</dd></div>@endif
                <div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a></dd></div>
                @includeWhen($isExpense, 'recurring.partials.made-from')
                @include('bank.partials.at-the-bank')
                <div><dt>Recorded</dt><dd><time datetime="{{ $recordedOn }}">{{ Figures::words($recordedOn) }}</time>@if ($recordedBy !== null) by {{ $recordedBy }}@endif</dd></div>
                @if ($refunded !== null)<div><dt>Refunds</dt><dd><a class="entry-no" href="{{ route('expenses.show', $refunded['document']) }}">{{ $refunded['document']->label() }}</a></dd></div>@endif
                @if ($copied_from !== null)<div><dt>Copied from</dt><dd><a class="entry-no" href="{{ route('expenses.show', $copied_from['document']) }}">{{ $copied_from['document']->label() }}</a></dd></div>@endif
                @if ($copies !== [])<div><dt>Copied to</dt><dd>@foreach ($copies as $copy)<a class="entry-no" href="{{ route('expenses.show', $copy['document']) }}">{{ $copy['document']->label() }}</a>@if (! $loop->last), @endif @endforeach</dd></div>@endif
            </dl>
            <table class="amount-table rtable">
                <caption class="visually-hidden">The lines of {{ $name }}</caption>
                <thead><tr><th scope="col">Account</th><th scope="col">Line memo</th><th scope="col" class="num">Amount</th></tr></thead>
                <tbody>
                    @foreach ($document->lines as $line)
                        @php($kind = ExpenseWords::documentLineKind($document->kind, $line->account))
                        <tr><td class="lead"><span class="code">{{ $line->account->code }}</span> {{ $line->account->name }}@if ($kind !== null)@include('expenses.partials.line-kind', ['words' => $kind])@endif</td><td class="full" data-label="Line memo">{{ $line->memo }}</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($line->amount_minor) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="total-row"><td class="full">{{ $isRefund ? 'Refunded' : 'Paid' }}</td><td class="hide-phone"></td><td class="num main-amount" data-label="Amount">{{ Settling::plain($document->amount_minor) }}</td></tr></tfoot>
            </table>
            <p class="final-line">{{ Icon::svg('lock') }}<span>Recorded documents are final: nothing changes them. A mistake is corrected by a void{{ $isExpense ? ', or by "Void and copy"' : '' }}.</span></p>
        </section>

        @if ($refunds !== [])
            <section class="panel" aria-labelledby="rf-{{ $key }}">
                <div class="panel-heading"><div><h2 id="rf-{{ $key }}">Refunds linked to it</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Refunds linked to {{ $name }}</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Refund</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($refunds as $refund)
                            <tr @if ($refund['void_date'] !== null) class="is-void" @endif><td data-label="Date"><time datetime="{{ $refund['date'] }}">{{ Figures::short($refund['date']) }}</time></td><td class="lead"><a class="entry-no" href="{{ route('expenses.show', $refund['document']) }}">{{ $refund['document']->label() }}</a>@if ($refund['document']->memo !== null), {{ $refund['document']->memo }}@endif @if ($refund['void_date'] !== null)<div class="chips"><span class="chip off">Void {{ Figures::short($refund['void_date']) }}</span></div>@endif</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($refund['document']->amount_minor) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($left_to_refund !== null)
                    <dl class="figure-rows doc-totals">
                        <div><dt>{{ $name }}</dt><dd>{{ Settling::plain($document->amount_minor) }}</dd></div>
                        <div><dt>Refunded</dt><dd>{{ Settling::plain(-$refundedMinor) }}</dd></div>
                        <div class="total-fig"><dt>A refund linked to it can still be up to</dt><dd>{{ Settling::plain($left_to_refund->minor()) }}</dd></div>
                    </dl>
                @endif
            </section>
        @endif

        @include('expenses.partials.receipts')

        @can('record-expenses')
            @if ($void === null)
                <section class="panel" aria-labelledby="act-{{ $key }}">
                    <div class="panel-heading"><div><h2 id="act-{{ $key }}">{{ $canRefund ? 'Refunding, correcting' : 'Correcting' }}</h2></div></div>
                    <div class="doc-actions">
                        @if ($canRefund)
                            <div>
                                <div class="cluster"><a class="button secondary" href="{{ route('expenses.refunds.create', ['expense' => $document->id]) }}">Record a refund</a></div>
                                <p class="action-words">Money {{ $document->contact->name }} pays back on this expense: parts returned, a charge reversed.</p>
                            </div>
                        @endif
                        @includeWhen($isExpense, 'recurring.partials.repeat', ['kind' => 'expense', 'id' => $document->id, 'words' => "For a payment that comes again. It opens a new schedule filled from {$name}: you say how often and from when. {$name} does not change."])
                        @include('expenses.partials.void-action', [
                            'words' => 'For a mistake: a wrong account, amount, vendor or date. A void turns its entry around, dated in open books; the '.ExpenseWords::noun($document).' keeps its number.'.($isExpense ? ' "Void and copy" then opens the form filled from it.' : ''),
                            'void' => route('expenses.void', $document),
                            'copy' => $isExpense ? route('expenses.void', ['expense' => $document->id, 'copy' => 1]) : null,
                        ])
                    </div>
                </section>
            @endif
        @endcan
    </div>
@endsection
