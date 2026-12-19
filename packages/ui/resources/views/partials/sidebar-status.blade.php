{{--
    The quiet line under the signed-in person (from the platform: the backup line).
      status  text, and optionally link and href, and tone (warning or danger) for the link
      alert   true for the copy a phone shows under the top line when the line needs attention
--}}
<p class="sidebar-status{{ ($alert ?? false) ? ' phone-alert' : '' }}">{{ $status['text'] }}@if (($status['link'] ?? null) !== null)@if ($status['text'] !== '') · @endif<a href="{{ $status['href'] }}" @if (($status['tone'] ?? null) !== null) class="is-{{ $status['tone'] }}" @endif>{{ $status['link'] }}</a>@endif</p>
