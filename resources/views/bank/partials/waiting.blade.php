{{--
    "Not paid in yet" on the Bank page: what waits in undeposited funds.
      funds    the account; balance: its balance today (Anvil\Core\Money)
      waiting  App\Banking\UndepositedFunds::waiting()
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
<section class="panel" aria-labelledby="bk-wait">
    <div class="panel-heading"><div><p class="eyebrow">Not paid in yet</p><h2 id="bk-wait">Undeposited funds</h2></div>@if ($waiting !== [])@can('reconcile-bank')<a class="button secondary small" href="{{ route('bank.deposits.create') }}">New deposit</a>@endcan @endif</div>
    @if ($waiting === [])
        <p>Nothing is waiting: {{ BankPages::account($funds) }} is {{ Settling::plain($balance->minor()) }}.</p>
    @else
        @php($oldest = Dates::plain((string) $waiting[0]['payment']->payment_date))
        <p><strong>{{ Settling::words(array_sum(array_map(static fn (array $row): int => $row['payment']->amount_minor, $waiting))) }}</strong> in {{ Figures::count(count($waiting), 'payment', 'payments') }}, the oldest received <time datetime="{{ $oldest }}">{{ Figures::words($oldest) }}</time>.</p>
    @endif
    <p class="card-foot"><a href="{{ route('bank.undeposited') }}">Payments waiting to be paid in</a></p>
</section>
