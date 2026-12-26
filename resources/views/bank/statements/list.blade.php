{{--
    The statements an account ever finished, the newest first.
      account     App\Models\LedgerAccount
      statements  App\Banking\StatementReading::all()
      latest      the one that can be undone, or null
      here        the id of the statement this page is about, or null
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Ledger\Dates')
<table class="amount-table rtable">
    <caption class="visually-hidden">Finished statements of {{ BankPages::account($account) }}, the newest first</caption>
    <thead><tr><th scope="col">Ends on</th><th scope="col" class="num">Closing balance</th><th scope="col"><span class="visually-hidden">Report</span></th>@can('reconcile-bank')<th scope="col"><span class="visually-hidden">Undo</span></th>@endcan</tr></thead>
    <tbody>
        @foreach ($statements as $one)
            @php($on = Dates::plain($one->end_date))
            <tr>
                <td class="lead"><time datetime="{{ $on }}">{{ Figures::words($on) }}</time>@if ($one->undo !== null) <span class="chip off">Undone</span>@endif</td>
                <td class="num main-amount" data-label="Closing balance">{{ BankPages::balance($account, $one->closing_minor) }}</td>
                <td class="act">@if ($one->id === $here){{ 'This one' }}@else<a href="{{ route('bank.statements.show', $one) }}">{{ $one->undo === null ? 'Report' : 'See it' }}<span class="visually-hidden">, {{ Figures::words($on) }}, statement {{ $one->id }}</span></a>@endif</td>
                @can('reconcile-bank')<td class="act">@if ($one->id === $latest?->id)<a href="{{ route('bank.statements.undo', $one) }}">Undo<span class="visually-hidden"> the statement of {{ Figures::words($on) }}</span></a>@endif</td>@endcan
            </tr>
        @endforeach
    </tbody>
</table>
