{{--
    The method and the reference.
      ids      the two fields' ids
      given    method and reference as typed
      methods  value => words
      none     whether the method may be left out
--}}
<div class="field"><label for="{{ $ids[0] }}">Method</label><select id="{{ $ids[0] }}" name="method" {!! $problems->attributes($ids[0]) !!}>
    @if ($none)<option value="">Not given</option>@endif
    @foreach ($methods as $value => $label)
        <option value="{{ $value }}" @selected($value === $given[0])>{{ $label }}</option>
    @endforeach
</select>@include('books.partials.field-error', ['id' => $ids[0]])</div>
<div class="field"><label for="{{ $ids[1] }}">Reference</label><input id="{{ $ids[1] }}" name="reference" maxlength="100" autocomplete="off" value="{{ $given[1] }}" {!! $problems->attributes($ids[1]) !!}>@include('books.partials.field-error', ['id' => $ids[1]])</div>
