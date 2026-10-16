<?php

namespace App\Http\Controllers;

use Anvil\Ui\Appearance;
use Anvil\Ui\Color;
use Anvil\Ui\CustomTheme;
use Anvil\Ui\Fonts;
use Anvil\Ui\Palettes;
use Anvil\Ui\ThemeDeriver;
use App\Support\RequestAppearance;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Settings > Appearance: the eight themes, high contrast, a custom theme,
 * light or dark mode, and fonts. Choices are kept in cookies, because there
 * is no database for them yet.
 */
class AppearanceController extends Controller
{
    private const HEX = '/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i';

    /** The settings page. */
    public function edit(Request $request): View
    {
        $appearance = RequestAppearance::from($request);
        $custom = $appearance->formCustom();

        $values = [
            'theme' => (string) old('theme', $appearance->mode),
            'palette' => (string) old('palette', $appearance->palette),
            'font_heading' => (string) old('font_heading', $appearance->fontHeading),
            'font_body' => (string) old('font_body', $appearance->fontBody),
            'accent' => (string) old('accent', $custom->accent),
            'sidebar' => (string) old('sidebar', $custom->sidebar ?? ''),
            'tone' => (string) old('tone', $custom->tone),
            'heading' => (string) old('heading', $custom->heading),
            'corners' => (string) old('corners', $custom->corners),
        ];

        // The color pickers need a full hex value, and cannot be empty.
        $values['accent_picker'] = Color::isHex($values['accent']) ? Color::normalize($values['accent']) : $custom->accent;
        $values['sidebar_picker'] = Color::isHex($values['sidebar']) ? Color::normalize($values['sidebar']) : '#1f2937';

        $presets = [];

        foreach (Palettes::keys() as $key) {
            $preset = Palettes::startingPoint($key);

            if ($preset !== null) {
                $presets[$key] = $preset->toArray();
            }
        }

        return view('settings.appearance', [
            'values' => $values,
            'cards' => [...Palettes::shipped(), Palettes::CUSTOM],
            'presets' => $presets,
            'preview' => $this->previewFor($values),
        ]);
    }

    /** Save the choices and remember them in cookies. */
    public function update(Request $request): RedirectResponse
    {
        $palettes = [...Palettes::shipped(), Palettes::CUSTOM];

        $rules = [
            'theme' => ['required', Rule::in(Appearance::MODES)],
            'palette' => ['required', Rule::in($palettes)],
            'font_heading' => ['required', Rule::in(array_keys(Fonts::HEADINGS))],
            'font_body' => ['required', Rule::in(array_keys(Fonts::BODIES))],
        ];

        if ($request->input('palette') === Palettes::CUSTOM) {
            $rules += $this->customRules();
        }

        $validated = Validator::make($request->all(), $rules, $this->messages())->validate();

        $response = redirect()
            ->route('appearance.edit')
            ->with('status', 'Appearance saved.');

        $cookies = [
            Appearance::THEME_COOKIE => $validated['theme'],
            Appearance::PALETTE_COOKIE => $validated['palette'],
            Appearance::FONT_HEADING_COOKIE => $validated['font_heading'],
            Appearance::FONT_BODY_COOKIE => $validated['font_body'],
        ];

        foreach ($cookies as $name => $value) {
            // The page script reads and writes these, so they are not HttpOnly.
            $response->withCookie($this->cookie($request, $name, $value, httpOnly: false));
        }

        // The custom choices are only replaced when the custom theme is chosen,
        // so switching to another theme and back keeps them.
        if ($validated['palette'] === Palettes::CUSTOM) {
            $custom = CustomTheme::make(
                $validated['accent'],
                $validated['sidebar'] ?? null,
                $validated['tone'],
                $validated['heading'],
                $validated['corners'],
            );

            // Encrypted by the cookie middleware; only the server can read it.
            $response->withCookie($this->cookie($request, Appearance::CUSTOM_COOKIE, $custom->toJson(), httpOnly: true));
        }

        return $response;
    }

    /** The full set of colors for a custom theme, for the live preview. */
    public function preview(Request $request): JsonResponse
    {
        $validated = Validator::make($request->query(), $this->customRules(), $this->messages())->validate();

        $theme = CustomTheme::make(
            $validated['accent'],
            $validated['sidebar'] ?? null,
            $validated['tone'],
            $validated['heading'],
            $validated['corners'],
        );

        return response()->json($theme->derive()->toArray());
    }

    /**
     * The generated stylesheet for the saved custom theme. The address carries
     * a fingerprint of the choices (?v=...), so a copy is kept until they change.
     */
    public function stylesheet(Request $request): Response
    {
        $custom = CustomTheme::fromJson($request->cookie(Appearance::CUSTOM_COOKIE));

        if ($custom === null) {
            abort(404);
        }

        $hash = $custom->hash();
        $current = hash_equals($hash, (string) $request->query('v'));

        return response($custom->derive()->css(), 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
            'ETag' => '"'.$hash.'"',
            'Vary' => 'Cookie',
            // A copy is kept for a year only when the address names these exact
            // choices. An out-of-date address gets the current colors, uncached.
            'Cache-Control' => $current ? 'private, max-age=31536000, immutable' : 'no-store',
        ]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function customRules(): array
    {
        return [
            'accent' => ['required', 'string', 'regex:'.self::HEX],
            'sidebar' => ['nullable', 'string', 'regex:'.self::HEX],
            'tone' => ['required', Rule::in(ThemeDeriver::TONES)],
            'heading' => ['required', Rule::in(array_keys(ThemeDeriver::HEADING_FONTS))],
            'corners' => ['required', Rule::in(array_keys(ThemeDeriver::CORNERS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'accent.required' => 'Enter an accent color, like #1d5fbf.',
            'accent.regex' => 'The accent color must be a hex value like #1d5fbf.',
            'sidebar.regex' => 'The sidebar color must be a hex value like #0b2a4f, or empty.',
            'tone.in' => 'Choose cool, neutral or warm for the page tone.',
            'heading.in' => 'Choose one of the listed heading fonts.',
            'corners.in' => 'Choose square, soft or round corners.',
            'theme.in' => 'Choose light, dark or follow the device.',
            'palette.in' => 'Choose one of the listed themes.',
            'font_heading.in' => 'Choose one of the listed heading fonts.',
            'font_body.in' => 'Choose one of the listed body fonts.',
        ];
    }

    private function cookie(Request $request, string $name, string $value, bool $httpOnly): Cookie
    {
        return cookie(
            $name,
            $value,
            Appearance::COOKIE_DAYS * 24 * 60,
            '/',
            null,
            $request->isSecure(),
            $httpOnly,
            false,
            'lax',
        );
    }

    /**
     * The derived colors for the custom fields as they stand, or null if the
     * values are not (yet) a valid custom theme.
     *
     * @param  array<string, string>  $values
     * @return array{light: array<string, string>, dark: array<string, string>, adjustments: list<string>}|null
     */
    private function previewFor(array $values): ?array
    {
        try {
            return CustomTheme::make(
                $values['accent'],
                $values['sidebar'] === '' ? null : $values['sidebar'],
                $values['tone'],
                $values['heading'],
                $values['corners'],
            )->derive()->toArray();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
