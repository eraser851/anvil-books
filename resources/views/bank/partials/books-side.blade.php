{{--
    What bank lines are, or may be, in the books: each thing by its name, where it opens, with its words, date and
    amount. Two or more end with what they come to together.
      label    "Suggested", "Possible, 1 of 2", "In the books"
      account  App\Models\LedgerAccount
      items    as BankPages::inTheBooks() gives them
      why      a sentence under them, or null (optional)
      confirm  what confirms this answer alone, as bank.match.confirm-one takes it: form, button, bank (optional; shown to who may)
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
<div class="m-side m-books"><p class="m-label">{{ $label }}</p><ul class="m-lines">
    @foreach ($items as $item)
        <li><span class="m-what">@if ($item['url'] !== null)<a class="entry-no" href="{{ $item['url'] }}">{{ $item['name'] }}</a>@else<strong>{{ $item['name'] }}</strong>@endif<span class="m-sub">{{ $item['words'] }}, <time datetime="{{ $item['date'] }}">{{ Figures::short($item['date']) }}</time></span></span><span class="m-amt num">{{ Settling::plain($item['amount']) }}<span class="m-dir">{{ BankPages::direction($account, $item['amount']) }}</span></span></li>
    @endforeach
    @if (count($items) > 1)<li class="m-sum"><span class="m-what">Together</span><span class="m-amt num">{{ Settling::plain(array_sum(array_column($items, 'amount'))) }}</span></li>@endif
</ul>@if (($why ?? null) !== null)<p class="m-why">{{ $why }}</p>@endif @if (($confirm ?? null) !== null)@can('reconcile-bank')<div class="m-act">@include('bank.match.confirm-one', $confirm)</div>@endcan @endif</div>
