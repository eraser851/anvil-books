@extends('anvil-ui::layouts.app')

{{--
    Contacts (ContactsController@index; mockups/books-0.6, contacts).
      contacts  every contact, by name
      today     the balances' date
      report    App\Ledger\Reports\ByContactReport on that date
      owes      contact id => what they owe you (Money)
      owed      contact id => what you owe them (Money)
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')

@section('title', 'Contacts')
@section('heading', 'Contacts')
@section('actions')
    @can('manage-contacts')
        <a class="button primary" href="{{ route('contacts.create') }}">Add a contact</a>
    @endcan
@endsection

@section('content')
    <p class="page-lead">Customers and vendors. A line on receivables or payables names one, so who owes what adds up to those accounts. Balances on <time datetime="{{ $today }}">{{ Figures::words($today) }}</time>.</p>
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif
        <section class="panel" aria-labelledby="c-list">
            <div class="panel-heading"><div><h2 id="c-list">{{ Figures::count($contacts->count(), 'contact', 'contacts') }}</h2></div></div>
            <table class="amount-table rtable">
                <caption class="visually-hidden">Contacts and what they owe or are owed</caption>
                <thead><tr><th scope="col">Name</th><th scope="col">Kind</th><th scope="col" class="num">Owes you</th><th scope="col" class="num">You owe</th></tr></thead>
                <tbody>
                    @foreach ($contacts as $contact)
                        <tr>
                            <td class="lead"><a href="{{ route('contacts.show', $contact) }}">{{ $contact->name }}</a></td>
                            <td data-label="Kind">@if ($contact->is_customer)<span class="chip accent">Customer</span>@endif @if ($contact->is_vendor)<span class="chip">Vendor</span>@endif @if (! $contact->is_customer && ! $contact->is_vendor)<span class="muted-cell">Neither</span>@endif @if ($contact->retired_at !== null)<span class="chip warn">Retired</span>@endif</td>
                            <td class="num" data-label="Owes you">{{ isset($owes[$contact->id]) ? Figures::bracketed($owes[$contact->id]) : '' }}</td>
                            <td class="num" data-label="You owe">{{ isset($owed[$contact->id]) ? Figures::bracketed($owed[$contact->id]) : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="total-row"><td class="full">Totals</td><td class="hide-phone"></td><td class="num" data-label="Owes you">{{ Figures::bracketed($report->receivables['total']) }}</td><td class="num" data-label="You owe">{{ Figures::bracketed($report->payables['total']) }}</td></tr></tfoot>
            </table>
            @php
                $receivables = $report->receivables['account'];
                $payables = $report->payables['account'];
            @endphp
            <p class="sign-rule">@if ($receivables !== null)"Owes you" is {{ $receivables->code }} {{ $receivables->name }} by contact; @endif @if ($payables !== null)"You owe" is {{ $payables->code }} {{ $payables->name }} by contact. @endif A contact named on other lines owes and is owed nothing here. An amount in brackets is on the other side: a credit a customer holds, or money a vendor owes you.</p>
        </section>
    </div>
@endsection
