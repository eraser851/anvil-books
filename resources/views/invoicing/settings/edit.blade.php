@extends('anvil-ui::layouts.app')

{{--
    Settings › Invoicing (InvoicingSettingsController; mockups/books-0.7, settings-invoicing and
    settings-invoicing-number).
      values       terms, note, start_date, invoice_next, credit_next, carried_in_next: as typed
      problems     App\Http\Books\Problems
      startDate    the invoicing start date, or null
      fixed        whether a document exists, so the start date is fixed
      suggested    the date offered while none is set (the books' start date), or null
      receivables  the receivables account, or null
      prefixes     sequence key => prefix
      numbers      sequence key => [field, id, label, prefix label]
      last         sequence key => number and date given last, or null
      today        today's date
--}}

@use('App\Http\Books\Figures')

@php
    $account = $receivables === null ? 'receivables' : $receivables->code.' '.$receivables->name;
@endphp

@section('title', 'Invoicing')
@section('eyebrow', 'Settings')
@section('heading', 'Invoicing')

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        @include('books.partials.problems', ['title' => 'The settings weren\'t saved.'])
        @if ($startDate === null && ! $problems->any())
            <div class="notice info" role="status"><strong>Set the invoicing start date to begin.</strong> Nothing can be issued or carried in until it is set. It is offered as the day your books start; choose a later day if you start invoicing here later.</div>
        @endif

        <form method="post" action="{{ route('invoicing-settings.update') }}" class="panel" novalidate aria-label="Invoicing settings">
            @csrf
            <h2 class="field-label settings-part">New invoices</h2>
            <div class="form-grid">
                <div class="field"><label for="s-terms">Payment terms, in days</label><input id="s-terms" name="terms_days" inputmode="numeric" autocomplete="off" value="{{ $values['terms'] }}" {!! $problems->attributesWithHelp('s-terms') !!}><p class="help" id="s-terms-help">For customers with no terms of their own. 0: due on receipt.</p>@include('books.partials.field-error', ['id' => 's-terms'])</div>
                <div class="field span-all"><label for="s-note">Note printed on new invoices</label><textarea id="s-note" name="note" rows="3" {!! $problems->attributesWithHelp('s-note') !!}>{{ $values['note'] }}</textarea><p class="help" id="s-note-help">This is where to say how to pay you. Each new invoice starts with it and it can be changed on the draft. Statements print it too.</p>@include('books.partials.field-error', ['id' => 's-note'])</div>
            </div>

            <h2 class="field-label settings-part">Numbering</h2>
            <div class="form-grid number-pairs">
                @foreach ($numbers as $key => [$field, $id, $label, $prefixLabel])
                    <div class="field"><span class="field-label" id="{{ $id }}-prefix">{{ $prefixLabel }}</span><p class="readonly-value" aria-labelledby="{{ $id }}-prefix">{{ $prefixes[$key] }}</p></div>
                    <div class="field"><label for="{{ $id }}">{{ $label }}</label><input id="{{ $id }}" name="{{ $field }}" inputmode="numeric" autocomplete="off" value="{{ $values[$field] }}" {!! $problems->attributesWithHelp($id) !!}><p class="help" id="{{ $id }}-help">@if ($last[$key] !== null)Forward only. {{ $last[$key]['number'] }} was the last given.@elseif ($key === 'invoice')Forward only: to continue the numbers of your old books, set it once before the first invoice.@else Forward only.@endif</p>@include('books.partials.field-error', ['id' => $id])</div>
                @endforeach
            </div>
            <p class="help">A number is given only when a document is issued, never to a draft, and never used twice. A void document keeps its number. The prefixes are fixed.</p>

            <h2 class="field-label settings-part">Invoicing start date</h2>
            @if ($fixed && $startDate !== null)
                <p class="readonly-value"><time datetime="{{ $startDate }}">{{ Figures::words($startDate) }}</time></p>
                <p class="help">Fixed: documents exist, so the start date can't change. From this day receivables move only through invoices, credit notes, payments, refunds and write-offs: a journal entry can't post to {{ $account }}.</p>
            @else
                <div class="form-grid">
                    <div class="field"><label for="s-start">Invoicing start date</label><input type="date" id="s-start" name="start_date" value="{{ $values['start_date'] }}" {!! $problems->attributesWithHelp('s-start') !!}><p class="help" id="s-start-help">@if ($suggested !== null && $startDate === null)Offered as the day your books start. @endif Set once: it can change until the first invoice, credit or payment is entered, and is fixed from then on. From this day receivables move only through invoices, credit notes, payments, refunds and write-offs: a journal entry can't post to {{ $account }}.</p>@include('books.partials.field-error', ['id' => 's-start'])</div>
                </div>
            @endif
            <div class="cluster form-actions"><button type="submit" class="button primary">Save</button></div>
        </form>

        <section class="panel" aria-labelledby="s-movein">
            <div class="panel-heading"><div><h2 id="s-movein">Open invoices from before</h2></div></div>
            @if ($startDate !== null)
                <p>Invoices and credits from before <time datetime="{{ $startDate }}">{{ Figures::words($startDate) }}</time>, entered so they can be paid and aged. They post nothing.</p>
                <div class="cluster"><a class="button secondary" href="{{ route('invoicing-settings.carry-in') }}">Carried-in items</a></div>
            @else
                <p>Invoices and credits from before the invoicing start date are entered as carried-in items, so they can be paid and aged. They post nothing. Set the start date first.</p>
            @endif
        </section>
    </div>
@endsection
