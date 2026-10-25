<!DOCTYPE html>
{{--
    The page frame: head, scripts and the attributes that choose the look.
    The server writes the attributes from the person's cookies, so the first
    paint is already right. There is no inline script or style anywhere; the
    Content Security Policy forbids both.
--}}
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
      data-theme="{{ $appearance->theme }}"
      data-theme-mode="{{ $appearance->mode }}"
      data-palette="{{ $appearance->palette }}"
      data-font-heading="{{ $appearance->fontHeading }}"
      data-font-body="{{ $appearance->fontBody }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@hasSection('title')@yield('title') · @endif{{ config('anvil.name') }}</title>
    <script src="{{ Vite::asset('packages/ui/resources/js/theme-init.js') }}"></script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if ($appearance->usesCustom())
        <link rel="stylesheet" href="{{ route('appearance.custom', ['v' => $appearance->customHash()]) }}" data-custom-theme>
    @endif
</head>
<body>
    @yield('body')
</body>
</html>
