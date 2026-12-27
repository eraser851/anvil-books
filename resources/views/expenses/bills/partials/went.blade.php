{{--
    What a payment or a credit was put on, paid back or taken off, by date, in one table
    (mockups/books-0.11, BM292, BM298 and BM299).
      name      the document's label
      caption   what the table is, for a screen reader
      second    the heading of its second column
      own       the word for what its own form put on a bill: "Paid", "Applied"
      settled, refunds  as App\Bills\SettlementReading gives them
--}}
@use('App\Http\Bills\BillLinks')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@php
    $rows = array_map(static fn (array $row): array => ['date' => $row['date'], 'to' => $row['bill'], 'amount' => $row['amount']->minor(), 'off' => false, 'what' => match (true) {
        $row['by_void'] => 'Released by the void',
        $row['amount']->isNegative() => 'Taken off'.((string) $row['reason'] === '' ? '' : ": {$row['reason']}"),
        $row['own_form'] => $own,
        default => 'Credit used',
    }], $settled);

    foreach ($refunds as $refund) {
        $rows[] = ['date' => $refund['date'], 'to' => $refund['document'], 'amount' => $refund['amount']->minor(), 'off' => ! $refund['stands'], 'what' => 'Paid back to you'.($refund['stands'] ? '' : ', then voided on '.Figures::short($refund['void_date']))];
    }

    // By date, what was on the same day in the order it was read.
    $dates = array_column($rows, 'date');
    $places = array_keys($rows);
    array_multisort($dates, $places, $rows);
@endphp
@if ($rows !== [])
    <table class="amount-table rtable">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead><tr><th scope="col">Date</th><th scope="col">{{ $second }}</th><th scope="col">What</th><th scope="col" class="num">Amount</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                <tr @if ($row['off']) class="is-void" @endif><td data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td><td class="lead"><a class="entry-no" href="{{ BillLinks::to($row['to']) }}">{{ $row['to']->label() }}</a></td><td data-label="What">{{ $row['what'] }}</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($row['amount']) }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endif
