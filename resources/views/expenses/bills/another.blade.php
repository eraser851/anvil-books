{{--
    "This is another bill with the number K-30418" (mockups/books-0.11, BM276): offered only once
    the form was refused because the vendor has a bill with that number. The tick is for that bill
    alone (App\Http\Bills\BillForm).
      same    App\Models\VendorBill, with its contact: the bill that has the number
      id      the tick's id on the page
      ticked  whether it is ticked
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@php($sameDate = Dates::plain((string) $same->bill_date))
<div @class(['keep-credit', 'bad' => ! $ticked])><label class="choice"><input type="checkbox" id="{{ $id }}" name="another" value="{{ $same->id }}" aria-describedby="{{ $id }}-help" @checked($ticked)> This is another bill with the number {{ $same->number }}</label><p class="help" id="{{ $id }}-help"><a class="entry-no" href="{{ route('expenses.bills.show', $same) }}">{{ $same->label() }}</a> from {{ $same->contact->name }} is for {{ Settling::words($same->total_minor) }}, dated <time datetime="{{ $sameDate }}">{{ Figures::words($sameDate) }}</time>. Tick only if the vendor used its number twice.</p></div>
