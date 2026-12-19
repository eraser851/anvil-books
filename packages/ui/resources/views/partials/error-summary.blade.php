{{--
    A summary of everything that needs fixing, above a form (BM18): each message is a
    link to its field, and the field repeats it, tied to itself (aria-describedby and
    aria-invalid, or the radio group's aria-describedby).

      title   the summary's heading (default "Some answers need fixing")
      fields  error key => the id of the field it belongs to. A key not listed links to
              "field-<key>" with dashes for underscores, as the field component names its
              inputs. A key listed with null has no field on the page: its message is text.
      bag     the error bag to read (default: the default bag)
--}}
@php
    $summaryBag = $errors->getBag($bag ?? 'default');
    $summaryFields = $fields ?? [];
@endphp
@if ($summaryBag->any())
    <div class="notice danger error-summary" role="alert">
        <strong>{{ $title ?? 'Some answers need fixing' }}</strong>
        <ul>
            @foreach ($summaryBag->messages() as $key => $messages)
                @php($target = array_key_exists($key, $summaryFields) ? $summaryFields[$key] : 'field-'.str_replace(['_', '.'], '-', $key))
                @foreach ($messages as $message)
                    <li>@if ($target !== null)<a href="#{{ $target }}">{{ $message }}</a>@else{{ $message }}@endif</li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif
