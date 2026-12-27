{{--
    Taking off a bill what was put on it, among what can happen next on the page of the bill, the
    payment or the credit; nothing when nothing stands. (No sheet draws it: mockups/books-0.11,
    NOTES.md.)
      settled  as App\Bills\BillReading or App\Bills\SettlementReading gives it
      words    what taking off is for
--}}
@use('App\Http\Sales\Settling')
@php
    $standing = array_values(array_filter($settled, static fn (array $row): bool => $row['stands']));
    $allowed = array_values(array_filter($standing, static fn (array $row): bool => $row['take_off']['allowed']));
@endphp
@if ($standing !== [])
    <div>
        <div class="cluster">
            @forelse ($allowed as $row)
                <a class="button secondary" href="{{ route('expenses.bills.take-off', $row['application_id']) }}">{{ isset($row['bill']) ? 'Take '.Settling::words($row['amount']->minor())." off {$row['bill']->label()}" : 'Take off '.Settling::words($row['amount']->minor())." of {$row['label']}" }}</a>
            @empty
                <span class="action-off">Not available now</span>
            @endforelse
        </div>
        <div class="action-words">
            <p>{{ $words }}</p>
            @if ($allowed === [])<p class="disabled-note">Taking it off is not available: @include('bank.partials.refusals', ['refusals' => $standing[0]['take_off']['refusals'], 'entryId' => null])</p>@endif
        </div>
    </div>
@endif
