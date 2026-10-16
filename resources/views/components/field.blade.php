{{--
    A labelled text-style input with its hint and its error message.

      name      the field name; the id is made from it
      label     the visible label
      type      the input type (default text)
      value     the current value; ignored when "secret" is set
      help      a short hint under the field
      optional  adds "(optional)" to the label
      secret    never writes the value back into the page (passwords)

    Any other attribute (autocomplete, maxlength, inputmode, required ...) goes
    onto the input. Errors come from the validation error bag.
--}}
@props([
    'name',
    'label',
    'type' => 'text',
    'value' => '',
    'help' => null,
    'optional' => false,
    'secret' => false,
])

@php
    $id = 'field-'.str_replace('_', '-', $name);
    $describedBy = trim(($help !== null ? $id.'-help ' : '').($errors->has($name) ? $id.'-error' : ''));
@endphp

<div class="field">
    <label for="{{ $id }}">{{ $label }}@if ($optional) <span class="muted">(optional)</span>@endif</label>
    <input id="{{ $id }}"
           type="{{ $type }}"
           name="{{ $name }}"
           @unless ($secret) value="{{ $value }}" @endunless
           @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
           @if ($errors->has($name)) aria-invalid="true" @endif
           {{ $attributes }}>
    @if ($help !== null)
        <p class="help" id="{{ $id }}-help">{{ $help }}</p>
    @endif
    @error($name)
        <p class="error" id="{{ $id }}-error">{{ $message }}</p>
    @enderror
</div>
