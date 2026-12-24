{{--
    The bank's side of a row of .match-list: its lines with their date and amount.
      label    "The bank's line", "In this file"
      account  App\Models\LedgerAccount
      lines    list of [words, date, amount, after the date or null, check number or null]
      books    whether it is drawn as the books' side is (optional)
      why      a sentence under them, or null (optional)
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
<div class="m-side @if ($books ?? false) m-books @endif"><p class="m-label">{{ $label }}</p><ul class="m-lines">
    @foreach ($lines as [$words, $date, $amount, $after, $check])
        <li><span class="m-what"><strong>{{ $words }}</strong><span class="m-sub"><time datetime="{{ $date }}">{{ Figures::short($date) }}</time>@if (BankPages::checkBeside($check, $words) !== null), check {{ $check }}@endif @if ($after !== null)({{ $after }})@endif</span></span><span class="m-amt num">{{ Settling::plain($amount) }}<span class="m-dir">{{ BankPages::direction($account, $amount) }}</span></span></li>
    @endforeach
</ul>@if (($why ?? null) !== null)<p class="m-why">{{ $why }}</p>@endif</div>
