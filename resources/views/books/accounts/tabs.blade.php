{{-- The Accounts tabs: the chart and the opening balances. current: "chart" or "opening". --}}
<nav class="subnav" aria-label="Accounts"><ul class="tabs">
    <li><a href="{{ route('accounts') }}" @if ($current === 'chart') aria-current="page" @endif>Chart of accounts</a></li>
    <li><a href="{{ route('opening') }}" @if ($current === 'opening') aria-current="page" @endif>Opening balances</a></li>
</ul></nav>
