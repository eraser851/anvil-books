@extends('anvil-ui::layouts.app')

{{--
    A customer's own page (CustomersController@show; mockups/books-0.7: customer,
    customer-credit; its estimates: mockups/books-0.13, customer). Its figures today, what can be done for it, and its documents, each
    row linking to its page. A list with nothing in it is not shown.
      contact      the customer (App\Models\Contact)
      page         App\Invoicing\CustomerPage::on() today, without the rows' actions
      open         this page's share of the open invoices, the oldest due first
      openCount    how many invoices are open; openPage, openPages, perPage the paging
      listLimit    how many of the latest invoices, payments, credit notes and refunds are listed
      invoiceCount every invoice of the customer dated today or before
      estimates    list of App\Estimates\EstimateReading, the newest first; estimateCount, how many there are
      news         what was just recorded (invoicing.partials.news), or null
      startDate    the invoicing start date, or null
--}}

@use('Anvil\Core\Money')
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')

@php
    $name = $page['customer']['name'];
    $today = $page['date'];
    $plain = static fn (int $minor): string => ($minor < 0 ? Money::MINUS : '').Money::ofMinor(abs($minor))->plain();
    $dollars = static fn (int $minor): string => Figures::money(Money::ofMinor($minor));
    $chips = ['open' => 'chip accent', 'part_paid' => 'chip accent', 'overdue' => 'chip warn', 'paid' => 'chip ok', 'written_off' => 'chip off', 'void' => 'chip off'];
    $actions = $page['actions'];
    $why = static fn (array $refusals): string => implode(' ', array_map(static fn ($refusal): string => $refusal->sentence, $refusals));
    $canSell = auth()->user()?->can('manage-sales') ?? false;
    $credit = $page['credit_minor'];
    $refused = array_values(array_filter([
        $actions['new_invoice']['allowed'] ? null : 'New invoice is not available: '.$why($actions['new_invoice']['refusals']),
        $actions['record_payment']['allowed'] ? null : 'Record a payment is not available: '.$why($actions['record_payment']['refusals']),
    ]));
    // Nothing recorded at all: one line says so, with why one of the page's buttons is missing, if one is.
    $new = $page['invoices'] === [] && $page['payments'] === [] && $page['credit_notes'] === [] && $page['refunds'] === [] && $credit === 0;
@endphp

@section('title', $name)
@section('eyebrow', 'Customer')
@section('heading', $name)

@section('actions')
    @can('manage-sales')
        @if ($actions['new_invoice']['allowed'])
            <a class="button primary" href="{{ route('sales.drafts.create', ['customer' => $contact->id]) }}">New invoice</a>
        @endif
        @if (! $page['customer']['retired'])
            <a class="button secondary" href="{{ route('sales.estimates.drafts.create', ['contact' => $contact->id]) }}">New estimate</a>
        @endif
        @if ($actions['record_payment']['allowed'])
            <a class="button secondary" href="{{ route('sales.payments.create', ['customer' => $contact->id]) }}">Record a payment</a>
        @endif
    @endcan
    <a class="button secondary" href="{{ route('sales.statement', ['customer' => $contact->id]) }}">Statement</a>
@endsection

@section('content')
    <div class="stack-lg">
        @include('invoicing.partials.news', ['news' => $news])
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @if ($page['customer']['retired'])
            <p class="lock-line">{{ Icon::svg('lock') }}<span><strong>Retired.</strong> {{ $name }} takes no new invoice. It stays on every report and document that names it.</span></p>
        @endif

        <div class="stat-strip" role="list">
            <div role="listitem"><p>{{ Icon::svg('journal', 'stat-icon') }}Owed</p><strong>{{ $dollars($page['owed_minor']) }}</strong><span class="stat-note">Open on invoices</span></div>
            <div role="listitem"><p>{{ Icon::svg('alert', 'stat-icon') }}Overdue</p><strong>{{ $dollars($page['overdue_minor']) }}</strong><span class="stat-note">@if ($page['overdue_count'] === 0)Past the due date: none @else{{ Figures::count($page['overdue_count'], 'invoice', 'invoices') }} past the due date @endif</span></div>
            <div role="listitem"><p>{{ Icon::svg('contacts', 'stat-icon') }}Credit</p><strong>{{ $dollars($credit) }}</strong><span class="stat-note">Paid in, not yet applied</span></div>
            <div role="listitem"><p>{{ Icon::svg('reports', 'stat-icon') }}Oldest due</p>
                @if ($page['oldest_due'] === null)
                    <strong class="word">Nothing open</strong>
                @else
                    <strong class="word"><time datetime="{{ $page['oldest_due'] }}">{{ Figures::short($page['oldest_due']) }}</time></strong>
                @endif
                <span class="stat-note">On <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></span>
            </div>
        </div>

        @if ($page['customer']['tax_exempt'])
            <p class="lock-line">{{ Icon::svg('info') }}<span><strong>Tax-exempt.</strong>@if (trim((string) $page['customer']['tax_exempt_note']) !== '') {{ rtrim(trim((string) $page['customer']['tax_exempt_note']), '.') }}.@endif No sales tax is charged, and this note is printed on every invoice.</span></p>
        @endif

        @if ($new)
            <p class="lock-line">{{ Icon::svg('info') }}<span>No invoice, payment, credit note or refund is recorded for {{ $name }} up to <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.@if ($canSell) {{ implode(' ', $refused) }}@endif</span></p>
        @endif

        @if ($canSell && ! $new)
            @php
                $groups = [[
                    'buttons' => array_values(array_filter([
                        $actions['apply_credit']['allowed'] ? ['Apply credit', route('sales.credit.apply', ['customer' => $contact->id]), 'primary'] : null,
                        $actions['refund_credit']['allowed'] ? ['Refund credit', route('sales.refunds.create', ['customer' => $contact->id]), $actions['apply_credit']['allowed'] ? 'secondary' : 'primary'] : null,
                    ])),
                    // With no credit at all, one plain sentence says so: the services' own
                    // sentences are about an amount asked for, and here none is.
                    'off' => $credit <= 0 && ! $actions['apply_credit']['allowed'] && ! $actions['refund_credit']['allowed']
                        ? ['Apply credit and Refund credit are not available: '.$name.' holds no credit on '.Figures::words($today).'.']
                        : array_values(array_filter([
                            $actions['apply_credit']['allowed'] ? null : 'Apply credit is not available: '.$why($actions['apply_credit']['refusals']),
                            $actions['refund_credit']['allowed'] ? null : 'Refund credit is not available: '.$why($actions['refund_credit']['refusals']),
                        ])),
                    'text' => $credit > 0
                        ? $name.' holds '.Figures::money(Money::ofMinor($credit)).' of credit: money paid in and not yet used. It pays an open invoice when you apply it, or goes back by a refund.'
                        : 'Credit is money a customer paid in and has not used. It pays an open invoice when you apply it, or goes back by a refund.',
                ]];
                if ($refused !== []) {
                    $groups[] = ['buttons' => [], 'off' => $refused, 'text' => 'Invoicing and payments for '.$name.'.'];
                }
            @endphp
            <section class="panel" aria-labelledby="cu-next">
                <div class="panel-heading"><div><h2 id="cu-next">Use the credit</h2></div></div>
                <div class="doc-actions">
                    @foreach ($groups as $group)
                        <div>
                            <div class="cluster">
                                @foreach ($group['buttons'] as [$label, $href, $kind])
                                    <a class="button {{ $kind }}" href="{{ $href }}">{{ $label }}</a>
                                @endforeach
                                @if ($group['buttons'] === [])
                                    <span class="action-off">Not available now</span>
                                @endif
                            </div>
                            <div class="action-words">
                                <p>{{ $group['text'] }}</p>
                                @foreach ($group['off'] as $sentence)
                                    <p class="disabled-note">{{ $sentence }}</p>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($openCount > 0)
            <section class="panel" aria-labelledby="cu-open">
                <div class="panel-heading"><div><h2 id="cu-open">Open invoices</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">{{ $name }}'s open invoices, the oldest due first</caption>
                    <thead><tr><th scope="col">Number</th><th scope="col">Issued</th><th scope="col">Due</th><th scope="col" class="num">Days past due</th><th scope="col" class="num">Total</th><th scope="col" class="num">Open</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                        @foreach ($open as $invoice)
                            <tr>
                                <td class="lead"><a class="entry-no" href="{{ route('sales.invoice', $invoice['invoice_id']) }}">{{ $invoice['number'] }}</a>@if ($invoice['carried_in']) <span class="chip">Carried in</span>@endif</td>
                                <td data-label="Issued"><time datetime="{{ $invoice['issue_date'] }}">{{ Figures::short($invoice['issue_date']) }}</time></td>
                                <td data-label="Due"><time datetime="{{ $invoice['due_date'] }}">{{ Figures::short($invoice['due_date']) }}</time></td>
                                <td class="num" data-label="Days past due">{{ $invoice['days_past_due'] }}</td>
                                <td class="num" data-label="Total">{{ $plain($invoice['total_minor']) }}</td>
                                <td class="num main-amount" data-label="Open">{{ $plain($invoice['open_minor']) }}</td>
                                <td data-label="Status"><span class="{{ $chips[$invoice['status']] ?? 'chip' }}">{{ $invoice['status_label'] }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full">Open on {{ Figures::short($today) }}</td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Open">{{ $plain($page['owed_minor']) }}</td><td class="hide-phone"></td></tr></tfoot>
                </table>
                @if ($openPages > 1)
                    @php($first = ($openPage - 1) * $perPage + 1)
                    <nav class="pager" aria-label="Pages of open invoices">
                        <p>Open invoices {{ $first }} to {{ $first + count($open) - 1 }} of {{ $openCount }}.</p>
                        <div class="cluster">
                            @if ($openPage > 1)
                                <a class="button secondary small" href="{{ route('sales.customer', ['contact' => $contact->id, 'open' => $openPage - 1]) }}#cu-open">Earlier due</a>
                            @endif
                            @if ($openPage < $openPages)
                                <a class="button secondary small" href="{{ route('sales.customer', ['contact' => $contact->id, 'open' => $openPage + 1]) }}#cu-open">Later due</a>
                            @endif
                        </div>
                    </nav>
                @endif
                <p class="sign-rule">An invoice is overdue from the day after its due date; days past due are 0 until then. "Owed" above is what is open on these invoices, before any credit.</p>
            </section>
        @endif

        @if ($estimates !== [])
            <section class="panel" aria-labelledby="cu-est">
                <div class="panel-heading"><div><h2 id="cu-est">Estimates</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">{{ $name }}'s estimates, the newest first</caption>
                    <thead><tr><th scope="col">Number</th><th scope="col">Date</th><th scope="col">Good until</th><th scope="col" class="num">Total</th><th scope="col" class="num">Left, before tax</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                        @foreach ($estimates as $reading)
                            @php($estimate = $reading->estimate)
                            @php($date = Dates::plain((string) $estimate->estimate_date))
                            @php($goodUntil = $estimate->good_until === null ? null : Dates::plain((string) $estimate->good_until))
                            <tr>
                                <td class="lead"><a class="entry-no" href="{{ route('sales.estimates.show', $estimate) }}">{{ $estimate->number }}</a></td>
                                <td data-label="Date"><time datetime="{{ $date }}">{{ Figures::short($date) }}</time></td>
                                <td data-label="Good until">@if ($goodUntil !== null)<time datetime="{{ $goodUntil }}">{{ Figures::short($goodUntil) }}</time>@else<span class="muted-cell">Not given</span>@endif</td>
                                <td class="num main-amount" data-label="Total">{{ $plain($estimate->total_minor) }}</td>
                                <td class="num" data-label="Left, before tax">@if ($reading->mayBeInvoiced()){{ $plain($reading->rest()) }}@else<span class="muted-cell">None</span>@endif</td>
                                <td class="full" data-label="Status">@include('estimates.partials.status', ['status' => $reading->state->value, 'replacedBy' => $reading->replacedBy])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($estimateCount > count($estimates))
                    <p class="card-foot muted small">The latest {{ $listLimit }} of {{ $estimateCount }}, the newest first. <a href="{{ route('sales.estimates', ['contact' => $contact->id]) }}">Every estimate of {{ $name }}</a></p>
                @endif
                <p class="sign-rule">An estimate is an offer. It is not part of what {{ $name }} owes, and not on its statement.</p>
            </section>
        @endif

        @if ($page['invoices'] !== [])
            <section class="panel" aria-labelledby="cu-inv">
                <div class="panel-heading"><div><h2 id="cu-inv">Recent invoices</h2></div><a class="button secondary small" href="{{ route('sales', ['customer' => $contact->id]) }}">All {{ Figures::count($invoiceCount, 'invoice', 'invoices') }}</a></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">{{ $name }}'s invoices, the newest first</caption>
                    <thead><tr><th scope="col">Number</th><th scope="col">Issued</th><th scope="col">Due</th><th scope="col" class="num">Total</th><th scope="col" class="num">Open</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                        @foreach ($page['invoices'] as $invoice)
                            <tr @class(['is-void' => $invoice['status'] === 'void'])>
                                <td class="lead"><a class="entry-no" href="{{ route('sales.invoice', $invoice['invoice_id']) }}">{{ $invoice['number'] }}</a>@if ($invoice['carried_in']) <span class="chip">Carried in</span>@endif</td>
                                <td data-label="Issued"><time datetime="{{ $invoice['issue_date'] }}">{{ Figures::short($invoice['issue_date']) }}</time></td>
                                <td data-label="Due"><time datetime="{{ $invoice['due_date'] }}">{{ Figures::short($invoice['due_date']) }}</time></td>
                                <td class="num main-amount" data-label="Total">{{ $plain($invoice['total_minor']) }}</td>
                                <td class="num" data-label="Open">{{ $plain($invoice['open_minor']) }}</td>
                                <td data-label="Status"><span class="{{ $chips[$invoice['status']] ?? 'chip' }}">{{ $invoice['status_label'] }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($invoiceCount > count($page['invoices']))
                    <p class="card-foot muted small">The latest {{ $listLimit }} of {{ $invoiceCount }}, the newest first. <a href="{{ route('sales', ['customer' => $contact->id]) }}">Every invoice of {{ $name }}</a></p>
                @endif
            </section>
        @endif

        @if ($page['payments'] !== [])
            <section class="panel" aria-labelledby="cu-pay">
                <div class="panel-heading"><div><h2 id="cu-pay">Payments received</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">{{ $name }}'s payments, the newest first</caption>
                    <thead><tr><th scope="col">Payment</th><th scope="col">Date</th><th scope="col">Method</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($page['payments'] as $payment)
                            <tr @class(['is-void' => $payment['void_date'] !== null])>
                                <td class="lead"><a href="{{ route('sales.payment', $payment['payment_id']) }}">{{ $payment['label'] }}</a>@if ($payment['void_date'] !== null) <span class="chip off">Void</span>@elseif ($payment['kept_as_credit']) <span class="chip accent">Kept as credit</span>@endif</td>
                                <td data-label="Date"><time datetime="{{ $payment['date'] }}">{{ Figures::short($payment['date']) }}</time></td>
                                <td data-label="Method">{{ $payment['method_and_reference'] }}</td>
                                <td class="num main-amount" data-label="Amount">{{ $plain($payment['amount_minor']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if (count($page['payments']) === $listLimit)
                    <p class="card-foot muted small">The latest {{ $listLimit }}, the newest first. The statement lists every one between two dates.</p>
                @endif
            </section>
        @endif

        @if ($page['credit_notes'] !== [])
            <section class="panel" aria-labelledby="cu-cn">
                <div class="panel-heading"><div><h2 id="cu-cn">Credit notes</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">{{ $name }}'s credit notes, the newest first</caption>
                    <thead><tr><th scope="col">Number</th><th scope="col">Date</th><th scope="col">Invoice</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($page['credit_notes'] as $note)
                            <tr @class(['is-void' => $note['void_date'] !== null])>
                                <td class="lead"><a class="entry-no" href="{{ route('sales.credit-note', $note['credit_note_id']) }}">{{ $note['number'] }}</a>@if ($note['carried_in']) <span class="chip">Carried in</span>@endif @if ($note['void_date'] !== null)<span class="chip off">Void</span>@endif</td>
                                <td data-label="Date"><time datetime="{{ $note['date'] }}">{{ Figures::short($note['date']) }}</time></td>
                                <td data-label="Invoice">{{ $note['invoice'] ?? 'None' }}</td>
                                <td class="num main-amount" data-label="Amount">{{ $plain($note['total_minor']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if (count($page['credit_notes']) === $listLimit)
                    <p class="card-foot muted small">The latest {{ $listLimit }}, the newest first. The statement lists every one between two dates.</p>
                @endif
            </section>
        @endif

        @if ($page['refunds'] !== [])
            <section class="panel" aria-labelledby="cu-rf">
                <div class="panel-heading"><div><h2 id="cu-rf">Refunds</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">{{ $name }}'s refunds, the newest first</caption>
                    <thead><tr><th scope="col">Refund</th><th scope="col">Date</th><th scope="col">Method</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($page['refunds'] as $refund)
                            <tr @class(['is-void' => $refund['void_date'] !== null])>
                                <td class="lead"><a href="{{ route('sales.refund', $refund['refund_id']) }}">{{ $refund['label'] }}</a>@if ($refund['void_date'] !== null) <span class="chip off">Void</span>@endif</td>
                                <td data-label="Date"><time datetime="{{ $refund['date'] }}">{{ Figures::short($refund['date']) }}</time></td>
                                <td data-label="Method">{{ $refund['method_and_reference'] }}</td>
                                <td class="num main-amount" data-label="Amount">{{ $plain($refund['amount_minor']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if (count($page['refunds']) === $listLimit)
                    <p class="card-foot muted small">The latest {{ $listLimit }}, the newest first. The statement lists every one between two dates.</p>
                @endif
            </section>
        @endif

        @php($canEdit = $canSell && (auth()->user()?->can('manage-contacts') ?? false))
        <p class="card-foot muted small">{{ $name }}'s address, email and phone are on <a href="{{ route('contacts.show', $contact) }}">the contact's page</a>@if ($canEdit); its terms and tax exemption on <a href="{{ route('sales.customers.edit', $contact) }}">its customer form</a>@endif.</p>
    </div>
@endsection
