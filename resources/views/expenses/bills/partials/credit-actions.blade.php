{{--
    Using what is left of a payment or a credit, and having it paid back (mockups/books-0.11, BM292);
    nothing when nothing is left.
      document  the payment or the credit, with its vendor
      left      what is left of it, in cents
      actions   use_credit, refund_credit (App\Bills\SettlementReading)
--}}
@use('App\Http\Sales\Settling')
@if ($left > 0)
    <div>
        <div class="cluster">
            @if ($actions['use_credit']['allowed'])<a class="button primary" href="{{ route('expenses.bills.credits.use', ['vendor' => $document->contact_id]) }}">Use the credit</a>@endif
            @if ($actions['refund_credit']['allowed'])<a class="button secondary" href="{{ route('expenses.bills.refunds.create', ['vendor' => $document->contact_id]) }}">Record a refund of it</a>@endif
            @if (! $actions['use_credit']['allowed'] && ! $actions['refund_credit']['allowed'])<span class="action-off">Not available now</span>@endif
        </div>
        <div class="action-words">
            <p>{{ $document->contact->name }} holds {{ Settling::words($left) }} of yours. It can pay a later bill, or be paid back to you.</p>
            @if (! $actions['use_credit']['allowed'])<p class="disabled-note">Using it is not available: @include('bank.partials.refusals', ['refusals' => $actions['use_credit']['refusals'], 'entryId' => null])</p>@endif
            @if (! $actions['refund_credit']['allowed'])<p class="disabled-note">A refund of it is not available: @include('bank.partials.refusals', ['refusals' => $actions['refund_credit']['refusals'], 'entryId' => null])</p>@endif
        </div>
    </div>
@endif
