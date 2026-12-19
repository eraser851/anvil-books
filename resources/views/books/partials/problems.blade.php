{{--
    What was refused, above a ledger form (mockups/books-0.6, NOTES.md section 3): a
    heading ("This entry wasn't posted.") and each problem, a link to its field.
      problems  App\Http\Books\Problems
      title     the heading
--}}
@if ($problems->any())
    <div class="notice danger error-summary" role="alert"><strong>{{ $title }}</strong>
        <ul>
            @foreach ($problems->summary() as $problem)
                <li>@if ($problem['anchor'] !== null)<a href="#{{ $problem['anchor'] }}">{{ $problem['text'] }}</a>@else{{ $problem['text'] }}@endif</li>
            @endforeach
        </ul>
    </div>
@endif
