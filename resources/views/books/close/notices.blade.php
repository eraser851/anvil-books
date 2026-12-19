{{-- What the last close did or refused, from the session. --}}
@if (session('status'))
    <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
@endif
@if (session('refused'))
    <div class="notice danger error-summary" role="alert"><strong>The books weren't closed.</strong><ul>@foreach (session('refused') as $sentence)<li>{{ $sentence }}</li>@endforeach</ul></div>
@endif
