{{--
    The four empty forms, each with what it is for (mockups/books-0.12, recurring-empty). Each is
    offered to whoever may write what it fills in.
      title  the panel's heading
--}}
@use('App\Http\Recurring\ScheduleWords')
@php
    $newKinds = [
        'bill' => 'A vendor\'s bill that comes every month, such as the rent. Each date opens the bill form, filled in.',
        'expense' => 'Something paid on the spot, from a bank account or a card. Each date opens the expense form, filled in.',
        'invoice' => 'A customer you bill the same way each time. Each date makes an invoice draft for you to issue.',
        'journal' => 'An entry with no bill or payment, such as a year\'s insurance used month by month. Each date makes a journal draft for you to post.',
    ];
@endphp
<section class="panel" aria-labelledby="new-kinds">
    <div class="panel-heading"><div><h2 id="new-kinds">{{ $title }}</h2></div></div>
    <div class="doc-actions">
        @foreach ($newKinds as $newKind => $newWords)
            @can(ScheduleWords::GATES[$newKind])
                <div>
                    <div class="cluster"><a class="button secondary" href="{{ route('recurring.schedules.create', $newKind) }}">New {{ ScheduleWords::noun($newKind) }} schedule</a></div>
                    <div class="action-words"><p>{{ $newWords }}</p></div>
                </div>
            @endcan
        @endforeach
    </div>
</section>
