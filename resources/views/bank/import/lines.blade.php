{{--
    Some of a file's lines as a table, with a box each or none.
      lines    list of App\Banking\SortedLine
      caption  what the table holds
      tick     null, "in" (new lines: ticked as the form says) or "anyway" (lines already here)
      form     App\Http\Banking\ImportForm
      fresh    whether the page is drawn for the first time, so that new lines are ticked
      account  App\Models\LedgerAccount
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@php($box = $tick === 'in' ? 'Import' : 'Import anyway')
<table class="amount-table rtable money-lines @if ($tick !== null) tick-table @endif">
    <caption class="visually-hidden">{{ $caption }}</caption>
    <thead><tr>@if ($tick !== null)<th scope="col" class="c-tick">{{ $box }}</th>@endif<th scope="col">The bank's words</th><th scope="col">Date</th><th scope="col" class="num">Amount</th></tr></thead>
    <tbody>
        @foreach ($lines as $sorted)
            @php($line = $sorted->line)
            @php($words = BankPages::shown($line->description, $line->memo))
            <tr>
                @if ($tick !== null)
                    <td class="c-tick"><label class="choice"><input type="checkbox" @if ($tick === 'in') name="in[]" value="{{ $line->number }}" @checked($fresh || in_array($line->number, $form->in, true)) @else name="anyway[{{ $line->number }}]" value="{{ $sorted->held }}" @checked(isset($form->anyway[$line->number])) @endif><span>{{ $box }}<span class="visually-hidden">: {{ $words }}, {{ Figures::words($line->date) }}, {{ Settling::plain($line->amountMinor) }}</span></span></label></td>
                @endif
                <td class="lead">{{ $words }}@if (($check = BankPages::checkBeside($line->checkNumber, $words)) !== null)<span class="m-sub">{{ $check }}</span>@endif</td>
                <td data-label="Date"><time datetime="{{ $line->date }}">{{ Figures::short($line->date) }}</time></td>
                <td class="num main-amount" data-label="Amount">{{ Settling::plain($line->amountMinor) }}<span class="m-dir">{{ BankPages::direction($account, $line->amountMinor) }}</span></td>
            </tr>
        @endforeach
    </tbody>
</table>
