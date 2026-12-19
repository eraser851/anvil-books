@extends('anvil-ui::layouts.app')

{{--
    Writing off an invoice's open balance (WriteOffsController; mockups/books-0.7, write-off).
      invoice         App\Models\Invoice
      date, account, reason   as typed
      key             the form's request key
      problems        App\Http\Books\Problems
      amount          what would be written off on the date, in cents, or null when nothing can be
      blocked         the refusals that stop any write-off of it (void, a write-off standing)
      accounts        list of [id, label]: the expense accounts
      defaultAccount  the bad debts account, or null
      closedThrough   the lock date, or null
--}}

@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')

@php
    $issueDate = Dates::plain((string) $invoice->issue_date);
    $dueDate = Dates::plain((string) $invoice->due_date);
@endphp

@section('title', 'Write off '.$invoice->number)
@section('eyebrow', 'Invoice '.$invoice->number)
@section('heading', 'Write off '.$invoice->number)

@section('content')
    <p class="page-lead">A <span class="term">write-off</span> gives up on what is left of an invoice: the whole open balance moves from receivables to an expense (bad debts).</p>
    <div class="stack-lg">
        @if ($blocked !== [])
            <section class="panel empty-state" aria-labelledby="wo-none">
                <p><strong id="wo-none">Nothing to write off</strong></p>
                @foreach ($blocked as $refusal)
                    <p>{{ $refusal->sentence }}</p>
                @endforeach
                <div class="cluster"><a class="button secondary" href="{{ route('sales.invoice', $invoice) }}">Back to {{ $invoice->number }}</a></div>
            </section>
        @else
            @include('books.partials.problems', ['title' => $invoice->number.' wasn\'t written off.'])
            @include('books.partials.lock-line', ['through' => $closedThrough, 'after' => 'A write-off is dated after it.'])

            <form method="post" action="{{ route('sales.write-offs.store', $invoice) }}" class="panel" novalidate aria-label="Write off {{ $invoice->number }}">
                @csrf
                <button type="submit" name="step" value="check" hidden tabindex="-1">Write off</button>
                <input type="hidden" name="key" value="{{ $key }}">
                <dl class="entry-facts">
                    <div><dt>Customer</dt><dd>{{ $invoice->bill_to_name }}</dd></div>
                    <div><dt>Issue date</dt><dd><time datetime="{{ $issueDate }}">{{ Figures::words($issueDate) }}</time></dd></div>
                    <div><dt>Due date</dt><dd><time datetime="{{ $dueDate }}">{{ Figures::words($dueDate) }}</time></dd></div>
                </dl>
                <div class="form-grid">
                    <div class="field"><span class="field-label">Amount: the whole open balance</span><p class="readonly-value">{{ Settling::words((int) $amount) }}</p></div>
                    <div class="field"><label for="wo-date">Date</label><input type="date" id="wo-date" name="date" value="{{ $date }}" {!! $problems->attributesWithHelp('wo-date') !!}><p class="help" id="wo-date-help">On or after the invoice's date and its last payment or credit.</p>@include('books.partials.field-error', ['id' => 'wo-date'])</div>
                    <div class="field"><label for="wo-account">Expense account</label><select id="wo-account" name="account" {!! $problems->attributesWithHelp('wo-account') !!}>
                        <option value="">Choose an account</option>
                        @foreach ($accounts as [$id, $label])
                            <option value="{{ $id }}" @selected((string) $id === $account)>{{ $label }}</option>
                        @endforeach
                    </select><p class="help" id="wo-account-help">@if ($defaultAccount !== null){{ $defaultAccount->code }} {{ $defaultAccount->name }} is the default; any expense account can be chosen.@else Any expense account can be chosen.@endif</p>@include('books.partials.field-error', ['id' => 'wo-account'])</div>
                    <div class="field span-all"><label for="wo-reason">Reason</label><textarea id="wo-reason" name="reason" rows="2" maxlength="500" {!! $problems->attributes('wo-reason') !!}>{{ $reason }}</textarea>@include('books.partials.field-error', ['id' => 'wo-reason'])</div>
                </div>
                <ul class="defs">
                    @if ((int) $invoice->tax_minor !== 0)
                        <li>The sales tax in it, {{ Settling::words((int) $invoice->tax_minor) }}, stays as charged: Anvil Books does not take tax back on a bad debt.</li>
                    @endif
                    <li>While it stands, {{ $invoice->number }} takes no payment, credit or void. Undoing it is a reversal.</li>
                </ul>
                <div class="cluster form-actions"><button type="submit" class="button primary" name="step" value="check">Write off {{ Settling::words((int) $amount) }}</button><a class="button secondary" href="{{ route('sales.invoice', $invoice) }}">Cancel</a></div>
                <p class="help">Next, one question says what will be recorded, before anything is.</p>
            </form>
        @endif
    </div>
@endsection
