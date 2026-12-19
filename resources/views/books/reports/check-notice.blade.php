{{--
    When the last ledger check found a fault, every report says so first (mockups/books-0.6,
    trial-balance-check-failed). failedCheck: LedgerCheckRecord::lastFailed(), or null.
--}}
@use('App\Ledger\LedgerCheck')
@if (($failedCheck ?? null) !== null)
    @php
        $fault = $failedCheck['faults'][0] ?? ['code' => '', 'sentence' => ''];
        $said = $fault['code'] === LedgerCheck::CHAIN_BROKEN
            ? 'Entry '.strtok($fault['sentence'], ' ').' no longer matches its fingerprint: something changed it outside '.config('anvil.name').', such as a database tool or a restore.'
            : $fault['sentence'];
    @endphp
    <div class="notice danger" role="alert"><strong>The ledger check found a problem.</strong> {{ $said }}@if (count($failedCheck['faults']) > 1) It found {{ count($failedCheck['faults']) - 1 }} more.@endif The figures below may be wrong until it is put right. <a href="{{ route('about.show') }}#ledger-check">The ledger check</a></div>
@endif
