{{--
    The books' part of Settings › About (the platform's page includes the view that
    config('anvil.views.about') names; mockups/books-0.14, BM402 and BM403): the two checks
    of the books, each with its last result and a button to run it now. The owner sees it,
    like the rest of the books. The states no sheet draws (never run, several problems, not
    finished, both failed) follow the same lines.
--}}
@use('Anvil\Core\Clock')
@use('App\Checks\Advice')
@use('App\Http\Books\Figures')
@use('App\Models\LedgerEntry')
@inject('ledgerCheck', 'App\Ledger\LedgerCheckRecord')
@inject('storedCheck', 'App\Checks\StoredCheckRecord')
@can('view-books')
    @php
        $last = $ledgerCheck->last();
        $opening = LedgerEntry::query()->where('kind', 'opening')->first();
        $first = LedgerEntry::query()->where('kind', '!=', 'opening')->orderBy('id')->value('number');
        $newest = LedgerEntry::query()->where('kind', '!=', 'opening')->orderByDesc('id')->first();
        $on = $last === null ? null : Clock::local($last['at'])->format('Y-m-d');
        $stored = $storedCheck->last();
        $storedOn = $stored === null ? null : Clock::local($stored['at'])->format('Y-m-d');
        $counted = static fn (?int ...$counts): string => in_array(null, $counts, true) ? 'Not checked to the end' : implode(' and ', array_map(number_format(...), $counts));
    @endphp
    <section class="panel" id="ledger-check" aria-labelledby="checks">
        <div class="panel-heading"><div><h2 id="checks">Checks of your books</h2></div><span class="chip">Owner only</span></div>
        <div class="stack">
            @if (session('documents-check-ran') && $stored !== null)
                @if ($stored['passed'])
                    <div class="notice success" role="status"><strong>The stored documents and files were checked. Nothing is wrong.</strong></div>
                @else
                    <div class="notice danger" role="alert"><strong>The check of stored documents and files {{ match (true) { $stored['found'] === 0 => 'could not be finished', $stored['found'] === 1 => 'found a problem', default => 'found '.number_format($stored['found']).' problems' } }}.</strong> Nothing was changed.</div>
                @endif
            @endif
            @if (session('ledger-check-status'))
                <div class="notice {{ ($last['passed'] ?? false) ? 'success' : 'danger' }}" role="status"><strong>{{ session('ledger-check-status') }}</strong></div>
            @endif
            <p>The ledger check works out every posted entry's fingerprint again and checks that the books add up. The other check looks at every stored PDF and attached file, and that documents agree with their lines. Neither changes anything.</p>
            <div class="stack-sm">
                <h3>Stored documents and files</h3>
                @if ($stored === null)
                    <p class="disabled-note">The stored documents and files have not been checked here yet.</p>
                @else
                    <dl class="figure-rows">
                        <div><dt>Last check</dt><dd><time datetime="{{ $storedOn }}">{{ Figures::words($storedOn) }}</time></dd></div>
                        <div><dt>Result</dt><dd>@if ($stored['passed'])<span class="chip ok">Passed</span>@else<span class="chip off">{{ match (true) { $stored['found'] === 0 => 'Not finished', $stored['found'] === 1 => 'Found a problem', default => 'Found '.number_format($stored['found']).' problems' } }}</span>@endif</dd></div>
                        <div><dt>Invoices and credit notes issued</dt><dd>{{ $counted($stored['counts']['invoices'], $stored['counts']['credit_notes']) }}</dd></div>
                        <div><dt>Estimates</dt><dd>{{ $counted($stored['counts']['estimates']) }}</dd></div>
                        <div><dt>Attached files</dt><dd>{{ $counted($stored['counts']['receipts']) }}</dd></div>
                        <div><dt>Bills, their payments and vendor credits</dt><dd>{{ $counted($stored['counts']['bills']) }}</dd></div>
                    </dl>
                    @if (! $stored['passed'])
                        <div class="stack-sm">
                            @if ($stored['faults'] !== [])
                                <ul class="defs">@foreach ($stored['faults'] as $fault)<li>@if ($fault['href'] !== null)<a class="entry-no" href="{{ $fault['href'] }}">{{ $fault['name'] }}</a>: @elseif ($fault['name'] !== ''){{ $fault['name'] }}: @endif{{ $fault['words'] }}</li>@endforeach</ul>
                            @endif
                            @if ($stored['found'] > count($stored['faults']))
                                <p>And {{ number_format($stored['found'] - count($stored['faults'])) }} more, not listed here.</p>
                            @endif
                            @foreach (Advice::on($stored) as $said)
                                <p>{{ $said }}</p>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>
            <div class="stack-sm">
                <h3>Ledger</h3>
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
            </div>
            <div class="cluster card-foot">
                <form method="post" action="{{ route('ledger.check') }}">@csrf<button type="submit" class="button secondary">Check the ledger now</button></form>
                <form method="post" action="{{ route('documents.check') }}">@csrf<button type="submit" class="button secondary">Check stored documents and files</button></form>
            </div>
            <p class="help">Run both after restoring a backup.</p>
            <details class="disclosure server-help">
                <summary>On a server</summary>
                <p><code>php artisan anvil:ledger:check</code> and <code>php artisan anvil:documents:check</code> run the same checks. Use the second when there are many thousands of stored files: a web server may stop waiting for this page before they are all read.</p>
            </details>
        </div>
    </section>
@endcan
