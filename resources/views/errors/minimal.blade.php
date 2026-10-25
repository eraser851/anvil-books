@extends('anvil-ui::layouts.plain')

{{--
    The one layout every error page uses. A page only sets:
      code     the status number
      title    the browser tab title and the heading
      message  a plain sentence about what happened and what to do
    No inline styles or scripts: the Content Security Policy forbids both.
--}}

@section('content')
    <div class="stack">
        <p class="eyebrow">Error @yield('code')</p>
        <h1>@yield('title')</h1>
        <p class="muted">@yield('message')</p>
        <div class="cluster">
            <a class="button primary" href="{{ url('/') }}">Go to the home page</a>
        </div>
    </div>
@endsection
