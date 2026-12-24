{{--
    How far each bank and card account is reconciled, beside closing the books (mockups/books-0.9, close). Drawn only
    once an account has a bank start.
      reconciled  App\Banking\StatementReading::accounts()
      before      the last month end that can be closed through, or the lock date when none can; null with neither
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@if ($reconciled !== [])
    <section class="panel" aria-labelledby="close-bank">
        <div class="panel-heading"><div><p class="eyebrow">Bank</p><h2 id="close-bank">Reconciled through</h2></div></div>
        <table class="amount-table rtable">
            <caption class="visually-hidden">Bank and card accounts, and how far each is reconciled</caption>
            <thead><tr><th scope="col">Account</th><th scope="col">Reconciled through</th>@if ($before !== null)<th scope="col">Before {{ Figures::short($before) }}</th>@endif</tr></thead>
            <tbody>
                @foreach ($reconciled as $row)
                    @php($through = $row['reconciled_through'])
                    <tr>
                        <td class="lead"><a href="{{ route('bank.account', $row['account']) }}">{{ BankPages::account($row['account']) }}</a></td>
                        <td data-label="Reconciled through">@if ($through === null){{ 'Not yet' }}@else<time datetime="{{ $through }}">{{ Figures::short($through) }}</time>@endif</td>
                        @if ($before !== null)<td class="full" data-label="Before {{ Figures::short($before) }}">@if ($row['started'] >= $before)<span class="chip">Started after it</span>@elseif ($through !== null && $through >= $before)<span class="chip ok">Reconciled</span>@else<span class="chip warn">Not reconciled</span>@can('reconcile-bank') <a href="{{ route('bank.reconcile', $row['account']) }}">Reconcile<span class="visually-hidden"> {{ BankPages::account($row['account']) }}</span></a>@endcan @endif</td>@endif
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="sign-rule">Closing does not wait for this, and reconciling works in closed books. A bank line found later in a closed month is recorded on the first open day.</p>
    </section>
@endif
