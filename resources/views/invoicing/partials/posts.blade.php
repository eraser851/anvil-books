{{--
    "What it posts" (mockups/books-0.7: the void forms, refund, write-off): the lines an entry
    will post, each a debit or a credit, with their totals. The same markup as the journal
    entry's own lines (books/journal/lines-table), so on a narrow screen each line reads as
    the entry's page does: the account's code and name, the contact, then its one figure.
      rows     list of account, contact, debit (cents or null), credit (cents or null), and
               sometimes kind: what a line that is not an expense is, in words (App\Http\Expenses\ExpenseWords)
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
            @php([$code, $name] = preg_match('/^(\d\S*) (.+)$/u', (string) $row['account'], $parts) === 1 ? [$parts[1], $parts[2]] : ['', (string) $row['account']])
            <tr><td class="lead">@if ($code !== '')<span class="code">{{ $code }}</span> @endif{{ $name }}@if (($row['kind'] ?? null) !== null)@include('expenses.partials.line-kind', ['words' => $row['kind']])@endif</td><td data-label="Contact" class="full">{{ $row['contact'] }}</td><td class="num" data-label="Debit">{{ $row['debit'] === null ? '' : Settling::plain($row['debit']) }}</td><td class="num" data-label="Credit">{{ $row['credit'] === null ? '' : Settling::plain($row['credit']) }}</td></tr>
        @endforeach
    </tbody>
    <tfoot><tr class="total-row"><td class="full">Totals</td><td class="hide-phone"></td><td class="num" data-label="Debit">{{ Settling::plain($debits) }}</td><td class="num" data-label="Credit">{{ Settling::plain($credits) }}</td></tr></tfoot>
</table>
