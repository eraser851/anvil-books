{{--
    What Home says of payments that have waited too long to be paid in.
      waitingLong  App\Banking\UndepositedFunds::waitingLong()
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@if ($waitingLong !== [])
    @php
        $oldest = $waitingLong[0];
        $since = Dates::plain((string) $oldest['payment']->payment_date);
        $many = count($waitingLong);
    @endphp
    <div class="notice warning facts-note" role="note"><strong>{{ Settling::words(array_sum(array_map(static fn (array $row): int => $row['payment']->amount_minor, $waitingLong))) }} has not been paid in.</strong> <p>{{ $many === 1 ? '1 payment is' : "{$many} payments are" }} in Undeposited funds{{ $many === 1 ? '' : ', the oldest' }} for {{ $oldest['days'] }} days, since <time datetime="{{ $since }}">{{ Figures::words($since) }}</time>. <a href="{{ route('bank.undeposited') }}">See {{ $many === 1 ? 'it' : 'them' }}</a></p></div>
@endif
