{{--
    A vendor's open bills, each with the amount put on it (mockups/books-0.11, BM289 and BM300).
      open      list of bill, owed: the oldest due first
      rows      bill id => the amount typed
      caption   what the table is, for a screen reader
      problems  App\Http\Books\Problems
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
<table class="amount-table rtable apply-table">
    <caption class="visually-hidden">{{ $caption }}</caption>
    <thead><tr><th scope="col">Bill</th><th scope="col">Due</th><th scope="col" class="num">Owed</th><th scope="col" class="num">Apply</th></tr></thead>
    <tbody>
        @foreach ($open as $row)
            @php
                $bill = $row['bill'];
                $field = 'a-'.$bill->id;
                $due = Dates::plain((string) $bill->due_date);
            @endphp
            <tr @class(['bad' => $problems->field($field) !== null])><td class="lead"><a class="entry-no" href="{{ route('expenses.bills.show', $bill) }}">{{ $bill->label() }}</a>@if ($bill->number !== null) <span class="doc-ref">{{ $bill->number }}</span>@endif @if ($bill->isCarriedIn()) <span class="chip">Carried in</span>@endif</td><td data-label="Due"><time datetime="{{ $due }}">{{ Figures::short($due) }}</time></td><td class="num main-amount" data-label="Owed">{{ Settling::plain($row['owed']) }}</td><td class="c-apply"><label for="{{ $field }}">Apply to {{ $bill->label() }}</label><input class="amount-in" id="{{ $field }}" name="apply[{{ $bill->id }}]" inputmode="decimal" autocomplete="off" value="{{ $rows[$bill->id] ?? '' }}" {!! $problems->attributes($field) !!}>@include('books.partials.field-error', ['id' => $field, 'class' => 'cell-error'])</td></tr>
        @endforeach
    </tbody>
</table>
