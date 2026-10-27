<!DOCTYPE html>
{{--
    The page frame: head, scripts and the attributes that choose the look.
    The server writes the attributes from the person's cookies (and the look for
    everyone), so the first paint is already right. There is no inline script or
    style anywhere; the Content Security Policy forbids both.

    data-mode-locked is set when the theme has one mode only (Terminal, Hearth, or
    the Omarchy theme followed): the page is drawn in that mode whatever the
    person's own choice (data-theme-mode), which comes back with another theme.

    $headLinks (from the platform): the product's icons and web manifest, as
    attribute lists for <link> elements.
--}}
@use('Anvil\Ui\Appearance')
@use('Anvil\Ui\Http\Controllers\AppearanceController')
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
      data-theme="{{ $appearance->theme }}"
      data-theme-mode="{{ $appearance->mode }}"
      data-palette="{{ $appearance->palette }}"
      data-font-heading="{{ $appearance->fontHeading }}"
      data-font-body="{{ $appearance->fontBody }}"
      @if ($appearance->lockedMode !== null) data-mode-locked="{{ $appearance->lockedMode }}" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@hasSection('title')@yield('title') · @endif{{ config('anvil.name') }}</title>
    @foreach ($headLinks ?? [] as $link)
        <link @foreach ($link as $attribute => $value){{ $attribute }}="{{ $value }}" @endforeach>
    @endforeach
    <script src="{{ Vite::asset('packages/ui/resources/js/theme-init.js') }}"></script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if ($appearance->usesCustom())
        @if ($appearance->customSource === Appearance::CUSTOM_EVERYONE)
            <link rel="stylesheet" href="{{ route('appearance.everyone', ['v' => $appearance->everyone->customHash()]) }}" data-custom-theme>
        @else
            <link rel="stylesheet" href="{{ route('appearance.custom', ['v' => $appearance->customHash()]) }}" data-custom-theme>
        @endif
    @endif
    @if ($appearance->followsOmarchy())
        <link rel="stylesheet" href="{{ AppearanceController::omarchyHref($appearance->omarchy) }}" data-omarchy-theme data-omarchy-hash="{{ $appearance->omarchy->hash() }}" data-status="{{ route('appearance.omarchy.status') }}">
    @endif
    @stack('head')
</head>
<body>
    @yield('body')
</body>
</html>
