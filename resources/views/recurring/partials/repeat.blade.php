{{--
    "Repeat this", among what can happen next on a document's page (mockups/books-0.12, repeat-this).
      kind   the kind of schedule it opens
      id     the document's id
      words  what it does
--}}
<div>
    <div class="cluster"><a class="button secondary" href="{{ route('recurring.schedules.create', ['kind' => $kind, 'from' => $id]) }}">Repeat this</a></div>
    <div class="action-words"><p>{{ $words }}</p></div>
</div>
