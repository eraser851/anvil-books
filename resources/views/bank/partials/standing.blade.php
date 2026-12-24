{{--
    Where an account stands with the bank, on a page about the account itself (mockups/books-0.9, account-checking).
    Nothing is drawn for an account with no bank start.
      standing  App\Http\Banking\AccountStanding::of()
--}}
@use('Anvil\Ui\Icon')
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@use('App\Ledger\Dates')
@use('App\Support\BooksIcons')
@if ($standing !== null)
    @php
        $latest = $standing['latest'];
        $out = $standing['outstanding'];
    @endphp
    <section class="panel no-print" aria-labelledby="at-bank">
        <div class="panel-heading"><div><p class="eyebrow">At the bank</p><h2 id="at-bank">{{ BankPages::account($standing['account']) }}</h2></div><a class="button secondary small" href="{{ route('bank.account', $standing['account']) }}">The bank's lines</a></div>
        <div class="stat-strip" role="list">
            <div role="listitem"><p>{{ Icon::svg('accounts', 'stat-icon') }}Books today</p><strong>{{ BankPages::balance($standing['account'], $standing['books']) }}</strong><span class="stat-note"><time datetime="{{ $standing['today'] }}">{{ Figures::words($standing['today']) }}</time></span></div>
            <div role="listitem"><p>{{ BooksIcons::svg('bank', 'stat-icon') }}The bank's last balance</p><strong>{{ BankPages::balance($standing['account'], $standing['last']['minor']) }}</strong><span class="stat-note"><time datetime="{{ $standing['last']['date'] }}">{{ Figures::words($standing['last']['date']) }}</time></span></div>
            <div role="listitem"><p>{{ Icon::svg('journal', 'stat-icon') }}Outstanding</p><strong>{{ Settling::plain($out['minor']) }}</strong><span class="stat-note">{{ $out['count'] === 0 ? 'Nothing the bank has not shown' : "{$out['count']}, in the books and not matched to the bank" }}</span></div>
            <div role="listitem"><p>{{ Icon::svg('check', 'stat-icon') }}Reconciled through</p>
                @if ($latest === null)
                    <strong class="word">Not yet</strong><span class="stat-note">Started <a href="{{ route('bank.starts.show', $standing['start']) }}">{{ Figures::short(Dates::plain($standing['start']->start_date)) }}</a></span>
                @else
                    <strong class="word"><time datetime="{{ Dates::plain($latest->end_date) }}">{{ Figures::words(Dates::plain($latest->end_date)) }}</time></strong><span class="stat-note"><a href="{{ route('bank.statements.show', $latest) }}">The report</a></span>
                @endif
            </div>
        </div>
    </section>
@endif
