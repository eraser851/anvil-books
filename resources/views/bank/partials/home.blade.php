{{--
    Home's word on the bank (HomeController; mockups/books-0.9: home, home-undeposited).
      bankPanel  to_match, and accounts (AccountsAtTheBank's rows), or null until an account has a start
      waitingLong  App\Banking\UndepositedFunds::waitingLong()
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@if ($bankPanel !== null)
    <section class="panel" aria-labelledby="home-bank">
        <div class="panel-heading"><div><p class="eyebrow">Bank</p><h2 id="home-bank">{{ $bankPanel['to_match'] === 0 ? 'Every bank line is matched' : Figures::count($bankPanel['to_match'], 'bank line', 'bank lines').' to match' }}</h2></div><a class="button secondary small" href="{{ route('bank') }}">Open the bank page</a></div>
        <dl class="figure-rows">
            @foreach ($bankPanel['accounts'] as $row)
                <div><dt>{{ BankPages::account($row['account']) }}</dt><dd class="word">@if ($row['reconciled_through'] === null)Not reconciled yet @else Reconciled through <time datetime="{{ $row['reconciled_through'] }}">{{ Figures::short($row['reconciled_through']) }}</time>@endif</dd></div>
            @endforeach
        </dl>
        @include('bank.partials.waiting-long')
    </section>
@else
    @include('bank.partials.waiting-long')
@endif
