{{--
    What was just done on another page, or nothing: one sentence ("bank_news"), or a sentence with what follows
    from it and what was not done ("bank_done", App\Http\Banking\BankNews). After a line was recorded by hand, the rule that could suggest the same
    ("bank_remember": match, what, words; App\Banking\RuleToRemember).
--}}
@if (session('bank_news') !== null)
    <div class="notice info" role="status"><p>{{ session('bank_news') }}</p></div>
@endif
@if (($done = session(App\Http\Banking\BankNews::KEY)) !== null)
    <div class="notice {{ $done['tone'] }}" role="status"><strong>{{ $done['title'] }}</strong>
        @if ($done['words'] !== [] || $done['link'] !== null)<p>{{ implode(' ', $done['words']) }}@if ($done['link'] !== null) <a href="{{ $done['link']['href'] }}">{{ $done['link']['text'] }}</a>@endif</p>@endif
        @foreach ($done['not'] as [$what, $why])
            <p><strong>{{ $what }}</strong> {{ $why }}</p>
        @endforeach
    </div>
@endif
@if (($again = session('bank_remember')) !== null)
    @can('reconcile-bank')
        <section class="panel" aria-labelledby="rm-h">
            <div class="panel-heading"><div><p class="eyebrow">Next time</p><h2 id="rm-h">Remember this?</h2></div></div>
            <p>A rule can suggest the same {{ $again['what'] }} when the bank writes {{ $again['words'] }} again. It only suggests: you still record each one.</p>
            <div class="cluster facts-note"><a class="button secondary" href="{{ route('bank.rules.create', ['match' => $again['match']]) }}">Remember this</a></div>
        </section>
    @endcan
@endif
