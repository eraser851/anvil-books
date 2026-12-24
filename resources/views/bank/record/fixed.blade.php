{{--
    The first fields of every such form: its date, and the line's account and amount, which are drawn and not typed.
      id     the date field's id
      label  the date's words
      money  the account's id: what is refused about it, or about the amount, is said under it and linked there
      help   a sentence under the account, or null (optional)
--}}
@php($sum = strstr($id, '-', true).'-amount')
<div class="field"><label for="{{ $id }}">{{ $label }}</label><input type="date" id="{{ $id }}" name="date" value="{{ $record->date() }}" {!! $problems->attributesWithHelp($id) !!}><p class="help" id="{{ $id }}-help">{{ $dateHelp }}</p>@include('books.partials.field-error', ['id' => $id])</div>
<div class="field"><span class="field-label">{{ App\Http\Banking\RecordWords::side($kind, $line->amount_minor) }}</span><div class="readonly-value" id="{{ $money }}" tabindex="-1">{{ App\Http\Banking\BankPages::account($account) }}</div>@if (($help ?? null) !== null)<p class="help">{{ $help }}</p>@endif @include('books.partials.field-error', ['id' => $money])</div>
<div class="field"><span class="field-label">Amount</span><div class="readonly-value num" id="{{ $sum }}" tabindex="-1">{{ App\Http\Sales\Settling::plain($record->amount()) }}</div>@include('books.partials.field-error', ['id' => $sum])</div>
