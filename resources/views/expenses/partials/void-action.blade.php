{{--
    Voiding a document, among what can happen next on its page; or, while something stands in the
    way, what that is, with a link to a refund that does (mockups/books-0.8, BM146, BM147, BM156).
      document      App\Models\Expense, App\Models\Transfer, or a bill, a payment, a credit or a refund of bills
      words         what a void is for
      void, copy    where Void and "Void and copy" go; copy is null when it is not offered
      voidRefusals  why it can't be voided now (empty when it can)
      documents     whether the refusals name bills, payments or credits, each to be a link (optional)
--}}
@use('App\Http\Expenses\ExpenseWords')
@php
    $refundsInTheWay = array_values(array_filter(array_map(static fn ($refusal): ?array => ExpenseWords::refundInTheWay($refusal, $document), $voidRefusals)));
    $others = array_values(array_filter($voidRefusals, static fn ($refusal): bool => ExpenseWords::refundInTheWay($refusal, $document) === null));
@endphp
<div>
    <div class="cluster">
        @if ($voidRefusals === [])
            <a class="button secondary" href="{{ $void }}">Void</a>
            @if ($copy !== null)<a class="button secondary" href="{{ $copy }}">Void and copy</a>@endif
        @elseif ($refundsInTheWay !== [])
            <span class="action-off">Not while @foreach ($refundsInTheWay as $refund)<a class="entry-no" href="{{ $refund['href'] }}">{{ $refund['text'] }}</a>{{ $loop->last ? '' : ($loop->remaining === 1 ? ' and ' : ', ') }}@endforeach {{ count($refundsInTheWay) === 1 ? 'links to it: void the refund first.' : 'link to it: void the refunds first.' }}</span>
        @else
            <span class="action-off">Not available now</span>
        @endif
    </div>
    <div class="action-words">
        <p>{{ $words }}</p>
        @if ($others !== [])
            <p class="disabled-note">Void is not available: @include('bank.partials.refusals', ['refusals' => $others, 'entryId' => $document->entry_id, 'documents' => $documents ?? false])</p>
        @endif
    </div>
</div>
