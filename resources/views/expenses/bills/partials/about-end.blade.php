{{--
    The last facts of a payment, a credit or a refund: its entry, the bank, who recorded it, and copies.
      document, entry, recordedBy, copied_from, copies  as its reading and App\Http\Bills\BillPages give them
      atTheBank  App\Http\Banking\AtTheBank::of(), when money moved (optional)
      returned   the match of the void of a payment the bank returned, or null (optional)
--}}
@use('Anvil\Core\Clock')
@use('App\Http\Bills\BillLinks')
@use('App\Http\Books\Figures')
@php($recordedOn = Clock::local($document->recorded_at)->format('Y-m-d'))
@if ($entry !== null)<div><dt>Posted as</dt><dd><a class="entry-no" href="{{ route('journal.entry', $entry) }}">{{ $entry->number }}</a></dd></div>@endif
@include('bank.partials.at-the-bank', ['atTheBank' => $atTheBank ?? []])
@if (($returned ?? null) !== null)<div><dt>Returned by the bank</dt><dd><a href="{{ route('bank.matches.show', $returned) }}"><time datetime="{{ $void['date'] }}">{{ Figures::words($void['date']) }}</time></a></dd></div>@endif
<div><dt>{{ $entry === null ? 'Carried in' : 'Recorded' }}</dt><dd><time datetime="{{ $recordedOn }}">{{ Figures::words($recordedOn) }}</time>@if ($recordedBy !== null) by {{ $recordedBy }}@endif</dd></div>
@if (($copied_from ?? null) !== null)<div><dt>Copied from</dt><dd><a class="entry-no" href="{{ BillLinks::to($copied_from) }}">{{ $copied_from->label() }}</a></dd></div>@endif
@if (($copies ?? []) !== [])<div><dt>Copied to</dt><dd>@foreach ($copies as $copy)<a class="entry-no" href="{{ BillLinks::to($copy) }}">{{ $copy->label() }}</a>@if (! $loop->last), @endif @endforeach</dd></div>@endif
