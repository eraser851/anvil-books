{{--
    The quiet line under the signed-in person (from the platform: the backup line).
      status  text, and optionally link and href, and tone (warning or danger) for the link
    The link stands on a line of its own under the text. A phone shows a copy under the top line when the line needs attention (the layout's
    aside.phone-alert).
--}}
<p class="sidebar-status">{{ $status['text'] }}@if (($status['link'] ?? null) !== null)@if ($status['text'] !== '')<br>@endif<a href="{{ $status['href'] }}" @if (($status['tone'] ?? null) !== null) class="is-{{ $status['tone'] }}" @endif>{{ $status['link'] }}</a>@endif</p>
