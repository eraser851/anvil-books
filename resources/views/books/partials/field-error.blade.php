{{--
    A field's own message, under it (id "<field>-error", which the field names in
    aria-describedby): a sentence, and sometimes a link with words after it.
      problems  App\Http\Books\Problems
      id        the field's id
      class     "error" under a field, "cell-error" in a line of an entry (default "error")
--}}
@php($fieldProblem = $problems->field($id))
@if ($fieldProblem !== null)
    <p class="{{ $class ?? 'error' }}" id="{{ $id }}-error">{{ $fieldProblem['text'] }}@if ($fieldProblem['link'] !== null) <a href="{{ $fieldProblem['link']['href'] }}">{{ $fieldProblem['link']['text'] }}</a>{{ $fieldProblem['link']['after'] }}@endif</p>
@endif
