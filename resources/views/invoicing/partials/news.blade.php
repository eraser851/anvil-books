{{--
    What was just recorded on a document's page, after a form (a void, a payment, a credit
    note, a write-off, a refund): done, by which entry; or, when the same form was sent again,
    that nothing new was recorded (mockups/books-0.7, payment-repeat).
      news  done (the sentence's start, "INV-1048 was voided"), entry, entry_id, again; or null
--}}
@if (($news ?? null) !== null)
    @if ($news['again'])
        <div class="notice info" role="status"><strong>This form was sent already.</strong> {{ $news['done'] }} {{ 'once' }}@if ($news['entry'] !== null), as <a class="entry-no" href="{{ route('journal.entry', $news['entry_id']) }}">{{ $news['entry'] }}</a>@endif; nothing new was recorded.</div>
    @else
        <div class="notice success" role="status"><strong>{{ $news['done'] }}@if ($news['entry'] !== null), as <a class="entry-no" href="{{ route('journal.entry', $news['entry_id']) }}">{{ $news['entry'] }}</a>@endif.</strong></div>
    @endif
@endif
