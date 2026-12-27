@extends('anvil-ui::layouts.app')

{{--
    A vendor credit, its own page (App\Http\Bills\BillPages; mockups/books-0.11: BM298
    vendor-credit, BM299 vendor-credit-refunded).
      document, on, figures, lines, entry, bill, settled, refunds, void, copied_from, copies, actions
                 as App\Bills\VendorCreditReading gives them
      receipts   App\Http\Expenses\DocumentPages: the receipts panel
      recordedBy, voidedBy  names, or null
      problems   App\Http\Books\Problems: a receipt that wasn't added
      news       what was just recorded (invoicing.partials.news), or null
--}}

@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $name = $document->label();
    $key = $document->id;
    $carriedIn = $document->isCarriedIn();
    $date = Dates::plain((string) $document->credit_date);
    $left = $figures['left_minor'];
    $voided = $void !== null && $void['date'] <= $on;
    $atOnce = in_array(true, array_map(static fn (array $row): bool => $row['own_form'] && ! $row['amount']->isNegative(), $settled), true);
    $releases = in_array(true, array_map(static fn (array $row): bool => $row['amount']->isNegative(), $settled), true);
    $onBill = $bill !== null && in_array(true, array_map(static fn (array $row): bool => $row['stands'] && $row['bill']->id === $bill->id, $settled), true);
@endphp

@section('title', $name)
@section('eyebrow', 'Vendor credit')
@section('heading', $name)
@section('actions')
    <div class="chips">
        @if ($void !== null)
            <span class="chip off">Void</span><span class="chip warn">Reversed by <a class="entry-no" href="{{ route('journal.entry', $void['entry']) }}">{{ $void['entry']->number }}</a></span>
        @elseif ($left > 0)
            <span class="chip accent">Credit left</span>
        @else
            @if ($figures['applied_minor'] > 0)<span class="chip ok">Applied</span>@endif
            @if ($figures['refunded_minor'] > 0)<span class="chip ok">Refunded</span>@endif
        @endif
        @if ($carriedIn)<span class="chip">Carried in</span>@endif
    </div>
@endsection

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The receipt wasn\'t added.'])
        @include('invoicing.partials.news')
        @include('expenses.partials.receipt-news')
        @include('expenses.bills.partials.void-news', ['noun' => 'credit'])

        <section class="panel" aria-labelledby="facts-{{ $key }}">
            <h2 id="facts-{{ $key }}" class="visually-hidden">About {{ $name }}</h2>
            <dl class="entry-facts">
                <div><dt>Vendor</dt><dd><a href="{{ route('expenses.vendors.show', $document->contact) }}">{{ $document->contact->name }}</a></dd></div>
                @if ($document->number !== null)<div><dt>The vendor's number</dt><dd>{{ $document->number }}</dd></div>@endif
                <div><dt>Credit date</dt><dd><time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dd></div>
                @if (! $carriedIn)<div><dt>On bill</dt><dd>@if ($bill === null)None @else<a class="entry-no" href="{{ route('expenses.bills.show', $bill) }}">{{ $bill->label() }}</a>@endif</dd></div>@endif
                @if ($document->memo !== null)<div><dt>Memo</dt><dd>{{ $document->memo }}</dd></div>@endif
                @include('expenses.bills.partials.about-end')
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
                    <tfoot><tr class="total-row"><td class="full">Total credit</td><td class="hide-phone"></td><td class="num main-amount" data-label="Amount">{{ Settling::plain($document->total_minor) }}</td></tr></tfoot>
                </table>
            @else
                <dl class="figure-rows doc-totals"><div class="total-fig"><dt>Amount carried in</dt><dd>{{ Settling::plain($document->total_minor) }}</dd></div></dl>
            @endif
            <p class="final-line">{{ Icon::svg('lock') }}<span>{{ $carriedIn ? 'A carried-in credit is from before the start date: it posted nothing here, because payables already held it, has no lines in Anvil Books, and is never changed.' : 'Recorded documents are final: nothing changes them. A mistake is corrected by a void'.($void === null ? ', or by "Void and copy"' : '').'.' }}</span></p>
        </section>

        <section class="panel" aria-labelledby="went-{{ $key }}">
            <div class="panel-heading"><div><h2 id="went-{{ $key }}">Where the credit went</h2></div></div>
            @if ($settled === [] && $refunds === [])
                <p>Nothing used or paid back yet.</p>
            @endif
            @include('expenses.bills.partials.went', ['caption' => "Where {$name} was used", 'second' => 'Bill or refund', 'own' => 'Applied'])
            <dl class="figure-rows doc-totals">
                <div><dt>Applied to bills</dt><dd>{{ Settling::plain($figures['applied_minor']) }}</dd></div>
                @if ($figures['refunded_minor'] !== 0)<div><dt>Refunded</dt><dd>{{ Settling::plain($figures['refunded_minor']) }}</dd></div>@endif
                <div class="total-fig"><dt>{{ $voided ? 'Credit after the void' : 'Left as credit' }}</dt><dd>{{ Settling::plain($left) }}</dd></div>
            </dl>
            <p class="sign-rule">On <time datetime="{{ $on }}">{{ Figures::words($on) }}</time>.{{ $atOnce ? ' Applied to its bill at once, up to what was owed on it.' : '' }}{{ $releases ? ' A minus was released: it no longer counts against that bill.' : '' }}</p>
        </section>

        @can('record-expenses')
            @if ($void === null && (! $carriedIn || $left > 0 || array_filter(array_column($settled, 'stands')) !== []))
                <section class="panel" aria-labelledby="act-{{ $key }}">
                    <div class="panel-heading"><div><h2 id="act-{{ $key }}">{{ $left > 0 ? ($carriedIn ? 'Using the credit' : 'Using the credit, correcting') : 'Correcting' }}</h2></div></div>
                    <div class="doc-actions">
                        @include('expenses.bills.partials.credit-actions')
                        @include('expenses.bills.partials.take-off', ['words' => 'For an amount put on the wrong bill. The bill is owed it again, and it is left as credit: nothing posts, and the credit stands.'])
                        @if (! $carriedIn)
                            @include('expenses.partials.void-action', [
                                'words' => 'For a credit recorded by mistake.'.($actions['void']['allowed'] ? ' The void turns its entry around'.($onBill ? " and takes the credit off {$bill->label()}, which is then owed again in part." : '.').' "Void and copy" then opens the form filled from it.' : ''),
                                'void' => route('expenses.bills.credits.void', $document),
                                'copy' => route('expenses.bills.credits.void', ['credit' => $document->id, 'copy' => 1]),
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
