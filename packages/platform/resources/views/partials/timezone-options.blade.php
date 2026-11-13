{{--
    The options of a time zone list: every zone PHP knows, as cities under a
    heading for each region (see Anvil\Platform\Support\TimeZoneList).
      zones   heading => [zone name => label]
      chosen  the zone that is selected
--}}
@foreach ($zones as $heading => $list)
                            <optgroup label="{{ $heading }}">
                                @foreach ($list as $zone => $label)
                                    <option value="{{ $zone }}" @selected($zone === $chosen)>{{ $label }}</option>
                                @endforeach
                            </optgroup>
@endforeach
