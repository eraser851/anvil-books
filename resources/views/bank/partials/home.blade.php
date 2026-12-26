{{--
    How far each bank account is reconciled, on Home (HomeController; mockups/books-0.9: home). Its lines to match, and
    the payments not paid in, are in Home's "To do".
      bankPanel  to_match, and accounts (AccountsAtTheBank's rows), or null until an account has a start
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@if ($bankPanel !== null)
    <section class="panel" aria-labelledby="home-bank">
        <div class="panel-heading"><div><h2 id="home-bank">Bank accounts reconciled through</h2></div><a class="button secondary small" href="{{ route('bank') }}">Open the bank page</a></div>
        <dl class="figure-rows">
            @foreach ($bankPanel['accounts'] as $row)
                <div><dt>{{ BankPages::account($row['account']) }}</dt><dd class="word">@if ($row['reconciled_through'] === null)Not reconciled yet @else<time datetime="{{ $row['reconciled_through'] }}">{{ Figures::short($row['reconciled_through']) }}</time>@endif</dd></div>
            @endforeach
        </dl>
        @if ($bankPanel['to_match'] === 0)
            <p class="card-foot muted small">Every bank line is matched.</p>
        @endif
    </section>
@endif
