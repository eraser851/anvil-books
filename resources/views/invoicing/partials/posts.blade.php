{{--
    "What it posts" (mockups/books-0.7: the void forms, refund, write-off): the lines an entry
    will post, each a debit or a credit, with their totals.
      rows     list of account, contact, debit (cents or null), credit (cents or null)
      caption  what the table is, for a screen reader ("The lines the void posts")
--}}
@use('App\Http\Sales\Settling')
@php
    $debits = array_sum(array_map(static fn (array $row): int => (int) $row['debit'], $rows));
    $credits = array_sum(array_map(static fn (array $row): int => (int) $row['credit'], $rows));
@endphp
<table class="amount-table rtable">
    <caption class="visually-hidden">{{ $caption }}</caption>
    <thead><tr><th scope="col">Account</th><th scope="col">Contact</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th></tr></thead>
    <tbody>
        @foreach ($rows as $row)
            <tr><td class="lead">{{ $row['account'] }}</td><td data-label="Contact" class="full">{{ $row['contact'] }}</td><td class="num" data-label="Debit">{{ $row['debit'] === null ? '' : Settling::plain($row['debit']) }}</td><td class="num" data-label="Credit">{{ $row['credit'] === null ? '' : Settling::plain($row['credit']) }}</td></tr>
        @endforeach
    </tbody>
    <tfoot><tr class="total-row"><td class="full">Totals</td><td class="hide-phone"></td><td class="num" data-label="Debit">{{ Settling::plain($debits) }}</td><td class="num" data-label="Credit">{{ Settling::plain($credits) }}</td></tr></tfoot>
</table>
