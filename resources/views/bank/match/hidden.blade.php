{{--
    Hidden fields.
      fields  list of [name, value]
--}}
@foreach ($fields as [$name, $value])
    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
@endforeach
