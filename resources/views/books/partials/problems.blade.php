{{--
    What was refused, above a ledger form (mockups/books-0.6, NOTES.md section 3): a
    heading ("This entry wasn't posted.") and each problem, a link to its field. A
    problem that belongs to no field (a void refused because a credit note names the
    invoice, say) is a sentence of its own under the heading, not a link.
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
            <p>{{ $problem['text'] }}</p>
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
