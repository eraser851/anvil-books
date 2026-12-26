{{--
    The books' part of Settings › About (the platform's page includes the view that
    config('anvil.views.about') names; mockups/books-0.6, settings-about): the ledger
    check, its last result, and a button to run it now. The owner sees it, like the
    rest of the ledger.
--}}
@use('Anvil\Core\Clock')
@use('App\Http\Books\Figures')
@use('App\Models\LedgerEntry')
@inject('ledgerCheck', 'App\Ledger\LedgerCheckRecord')
@can('view-books')
    @php
        $last = $ledgerCheck->last();
        $opening = LedgerEntry::query()->where('kind', 'opening')->first();
        $first = LedgerEntry::query()->where('kind', '!=', 'opening')->orderBy('id')->value('number');
        $newest = LedgerEntry::query()->where('kind', '!=', 'opening')->orderByDesc('id')->first();
        $on = $last === null ? null : Clock::local($last['at'])->format('Y-m-d');
    @endphp
    <section class="panel" aria-labelledby="ledger-check">
        <div class="panel-heading"><div><h2 id="ledger-check">Ledger check</h2></div><span class="chip">Owner only</span></div>
        @if (session('ledger-check-status'))
            <div class="notice {{ ($last['passed'] ?? false) ? 'success' : 'danger' }}" role="status"><strong>{{ session('ledger-check-status') }}</strong></div>
        @endif
        <p>The ledger check works out every posted entry's fingerprint again and compares it with the one stored when it posted, checks that every entry balances and that the whole ledger adds up to zero. If something changed an entry outside {{ config('anvil.name') }} (a database tool, a bad restore), it names the entry. It is evidence that nothing was altered, not a lock.</p>
        @if ($last === null)
            <p class="disabled-note">The ledger check has not been run here yet.</p>
        @else
            <dl class="figure-rows">
                <div><dt>Last check</dt><dd><time datetime="{{ $on }}">{{ Figures::words($on) }}</time></dd></div>
                <div><dt>Result</dt><dd>@if ($last['passed'])<span class="chip ok">Passed</span>@else<span class="chip off">Found a problem</span>@endif</dd></div>
                <div><dt>Entries checked</dt><dd>{{ $last['entries'] }}@if ($last['entries'] > 0):@if ($opening !== null) <a class="entry-no" href="{{ route('journal.entry', $opening) }}">{{ $opening->number }}</a>@endif @if ($newest !== null){{ $opening !== null ? 'and ' : '' }}{{ $first }} to <a class="entry-no" href="{{ route('journal.entry', $newest) }}">{{ $newest->number }}</a>@endif @endif</dd></div>
                <div><dt>The whole ledger</dt><dd>Debits {{ $last['debits']->plain() }} {{ $last['debits']->equals($last['credits']) ? '=' : 'and' }} credits {{ $last['credits']->plain() }}</dd></div>
            </dl>
            @if (! $last['passed'])
                <ul class="defs">@foreach ($last['faults'] as $fault)<li>{{ $fault['sentence'] }}</li>@endforeach</ul>
            @endif
        @endif
        <form method="post" action="{{ route('ledger.check') }}" class="cluster card-foot">@csrf<button type="submit" class="button secondary">Check the ledger now</button></form>
        <p class="help">Run it after restoring a backup.</p>
        <details class="disclosure server-help">
            <summary>On a server</summary>
            <p><code>php artisan anvil:ledger:check</code> runs the same check.</p>
        </details>
    </section>
@endcan
