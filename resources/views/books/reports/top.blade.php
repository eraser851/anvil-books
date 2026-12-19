{{--
    The reports' tabs. tab: the report shown.
--}}
<nav class="subnav" aria-label="Reports"><ul class="tabs">
    @foreach (['trial-balance' => ['reports', 'Trial balance'], 'ledger' => ['reports.ledger', 'General ledger'], 'balance-sheet' => ['reports.balance-sheet', 'Balance sheet'], 'income-statement' => ['reports.income-statement', 'Income statement'], 'by-contact' => ['reports.by-contact', 'By contact']] as $key => [$route, $label])
        <li><a href="{{ route($route) }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a></li>
    @endforeach
</ul></nav>
