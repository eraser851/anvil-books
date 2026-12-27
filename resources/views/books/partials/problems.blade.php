{{--
    What was refused, above a ledger form (mockups/books-0.6, NOTES.md section 3): a
    heading ("This entry wasn't posted.") and each problem, a link to its field. A
    problem that belongs to no field (a void refused because a credit note names the
    invoice, say) is a sentence of its own under the heading, not a link; it may begin
    with a link to what stands in the way, or link each document it names.
      problems  App\Http\Books\Problems
      title     the heading
--}}
@if ($problems->any())
    @php
        $linked = array_values(array_filter($problems->summary(), static fn (array $problem): bool => $problem['anchor'] !== null));
        $alone = array_values(array_filter($problems->summary(), static fn (array $problem): bool => $problem['anchor'] === null));
    @endphp
    <div class="notice danger error-summary" role="alert"><strong>{{ $title }}</strong>
        @foreach ($alone as $problem)
            <p>@if ($problem['lead'] !== null)<a href="{{ $problem['lead']['href'] }}">{{ $problem['lead']['text'] }}</a>{{ mb_substr($problem['text'], mb_strlen($problem['lead']['text'])) }}@elseif ($problem['documents']){{ App\Http\Bills\BillLinks::in($problem['text']) }}@else{{ $problem['text'] }}@endif</p>
        @endforeach
        @if ($linked !== [])
            <ul>
                @foreach ($linked as $problem)
                    <li><a href="#{{ $problem['anchor'] }}">{{ $problem['text'] }}</a></li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
