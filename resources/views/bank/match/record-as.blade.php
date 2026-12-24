{{--
    "Record as": what a bank line can be recorded as, each a link to its form (mockups/books-0.9, bank-no-suggestion).
      line  App\Models\BankLine
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\RecordWords')
<details class="record-as"><summary>Record as<span class="visually-hidden">{{ BankPages::which($line) }}</span></summary><ul>
    @foreach (RecordWords::offered($line->amount_minor) as $kind)
        <li><a href="{{ route('bank.record', [$line, $kind->value]) }}">{{ RecordWords::name($kind) }}</a><span>{{ RecordWords::help($kind, $line->amount_minor) }}</span></li>
    @endforeach
    @if ($line->amount_minor < 0)<li><a href="{{ route('bank.returned', $line) }}">The bank returned this payment</a><span>A customer's check or payment came back</span></li>@endif
</ul></details>
