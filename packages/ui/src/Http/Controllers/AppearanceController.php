<?php

namespace Anvil\Ui\Http\Controllers;

use Anvil\Ui\Appearance;
use Anvil\Ui\Color;
use Anvil\Ui\CustomTheme;
use Anvil\Ui\EveryoneLook;
use Anvil\Ui\Fonts;
use Anvil\Ui\InstallAppearance;
use Anvil\Ui\Omarchy;
use Anvil\Ui\OmarchyLook;
use Anvil\Ui\Palettes;
use Anvil\Ui\RequestAppearance;
use Anvil\Ui\ThemeDeriver;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

/**
 * Settings > Appearance: the twelve themes, High contrast, the Terminal and Hearth
 * presets, a custom theme, Follow Omarchy where it is offered, light or dark mode,
 * and fonts. A person's choices are kept in cookies, in their browser. The owner
 * also sets the look for everyone (the sign-in and setup pages, and anyone who has
 * not chosen), kept by the install (see InstallAppearance).
 */
class AppearanceController
{
    private const HEX = '/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i';

    /** The settings page. */
    public function edit(Request $request): View
    {
        $appearance = RequestAppearance::from($request);
        $custom = $appearance->formCustom();
        $omarchy = Omarchy::offered() ? ($appearance->omarchy ?? Omarchy::current()) : null;
        $everyone = $appearance->everyone ?? EveryoneLook::current();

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

        foreach (Palettes::startingPoints() as $key) {
            $preset = Palettes::startingPoint($key);

            if ($preset !== null) {
                $presets[$key] = $preset->toArray();
            }
        }

        $cards = [...($omarchy !== null || Omarchy::offered() ? [Palettes::OMARCHY] : []), ...Palettes::shipped(), Palettes::CUSTOM];

        $owner = Gate::has('manage-appearance') && Gate::allows('manage-appearance') && app()->bound(InstallAppearance::class);

        return view('anvil-ui::settings.appearance', [
            'appearance' => $appearance,
            'values' => $values,
            'cards' => $cards,
            'presets' => $presets,
            'preview' => $this->previewFor($values),
            'omarchy' => $omarchy,
            'omarchyOffered' => Omarchy::offered(),
            'everyone' => $everyone,
            'owner' => $owner,
            'everyoneValues' => [
                'palette' => (string) old('everyone_palette', $everyone->palette),
                'theme' => (string) old('everyone_theme', $everyone->mode),
                'font_heading' => (string) old('everyone_font_heading', $everyone->fontHeading),
                'font_body' => (string) old('everyone_font_body', $everyone->fontBody),
            ],
            'everyoneChoices' => $this->everyoneChoices($custom, Omarchy::offered()),
        ]);
    }

    /** Save the choices and remember them in cookies. */
    public function update(Request $request): RedirectResponse
    {
        $palettes = [...Palettes::shipped(), Palettes::CUSTOM, ...(Omarchy::offered() ? [Palettes::OMARCHY] : [])];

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

            // Encrypted by the cookie middleware; only the server reads it.
            $response->withCookie($this->cookie($request, Appearance::CUSTOM_COOKIE, $custom->toJson(), httpOnly: true));
        }

        return $response;
    }

    /**
     * "Use the look for everyone": forget the person's own mode, theme and fonts in
     * this browser. Their Custom colors are kept, so choosing Custom again brings them back.
     * It changes something, so it is posted from a form with the page's token; opening
     * its address does nothing.
     */
    public function useEveryone(Request $request): RedirectResponse
    {
        $response = redirect()
            ->route('appearance.edit')
            ->with('status', 'You now see the look for everyone.');

        foreach ([Appearance::THEME_COOKIE, Appearance::PALETTE_COOKIE, Appearance::FONT_HEADING_COOKIE, Appearance::FONT_BODY_COOKIE] as $name) {
            $response->withCookie(cookie()->forget($name, '/'));
        }

        return $response;
    }

    /**
     * Save the look for everyone (the owner only). Custom means the owner's own
     * Custom choices as they are now (BM8): a later change to their own Custom
     * theme does not change everyone's.
     */
    public function updateEveryone(Request $request): RedirectResponse
    {
        if (! app()->bound(InstallAppearance::class) || ! Gate::has('manage-appearance')) {
            abort(404);
        }

        Gate::authorize('manage-appearance');

        $appearance = RequestAppearance::from($request);
        $palettes = [...Palettes::shipped(), Palettes::CUSTOM, ...(Omarchy::offered() ? [Palettes::OMARCHY] : [])];

        $validated = Validator::make($request->all(), [
            'everyone_palette' => ['required', Rule::in($palettes)],
            'everyone_theme' => ['required', Rule::in(Appearance::MODES)],
            'everyone_font_heading' => ['required', Rule::in(array_keys(Fonts::HEADINGS))],
            'everyone_font_body' => ['required', Rule::in(array_keys(Fonts::BODIES))],
        ], [
            'everyone_palette.in' => 'Choose one of the listed themes for everyone.',
            'everyone_theme.in' => 'Choose light, dark or follow the device for everyone.',
            'everyone_font_heading.in' => 'Choose one of the listed heading fonts for everyone.',
            'everyone_font_body.in' => 'Choose one of the listed body fonts for everyone.',
        ])->validateWithBag('everyone');

        $look = [
            'palette' => $validated['everyone_palette'],
            'theme' => $validated['everyone_theme'],
            'font_heading' => $validated['everyone_font_heading'],
            'font_body' => $validated['everyone_font_body'],
        ];

        if ($look['palette'] === Palettes::CUSTOM) {
            $look['custom'] = $appearance->formCustom()->toArray();
        }

        try {
            app(InstallAppearance::class)->save($look);
        } catch (Throwable $exception) {
            return redirect()
                ->to(route('appearance.edit').'#everyone-title')
                ->withErrors(['everyone' => 'The look for everyone could not be saved. Check that this site may write to its data folder.'], 'everyone');
        }

        return redirect()
            ->to(route('appearance.edit').'#everyone-title')
            ->with('status', 'Saved for everyone.');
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

        return $this->css($custom->derive()->css(), $custom->hash(), $request, private: true);
    }

    /** The stylesheet for the Custom colors chosen for everyone. Not personal, so no cookie is read. */
    public function everyoneStylesheet(Request $request): Response
    {
        $custom = EveryoneLook::current()->custom;

        if ($custom === null) {
            abort(404);
        }

        return $this->css($custom->derive()->css(), $custom->hash(), $request, private: false);
    }

    /** The stylesheet for the current Omarchy theme. Its address carries the theme's fingerprint. */
    public function omarchyStylesheet(Request $request): Response
    {
        $omarchy = Omarchy::current();

        if ($omarchy === null) {
            abort(404);
        }

        return $this->css($omarchy->css(), $omarchy->hash(), $request, private: false);
    }

    /**
     * What the page needs to see whether the Omarchy theme has changed since it was
     * drawn: the fingerprint, the stylesheet's address and the mode. The page asks
     * when its window comes back into focus.
     */
    public function omarchyStatus(): JsonResponse
    {
        $omarchy = Omarchy::current();

        return response()->json($omarchy === null
            ? ['available' => false]
            : ['available' => true, 'hash' => $omarchy->hash(), 'href' => self::omarchyHref($omarchy), 'mode' => $omarchy->mode()])
            ->header('Cache-Control', 'no-store');
    }

    /** The address of the Omarchy stylesheet for this theme. */
    public static function omarchyHref(OmarchyLook $omarchy): string
    {
        return route('appearance.omarchy', ['v' => $omarchy->hash()], absolute: false);
    }

    private function css(string $css, string $hash, Request $request, bool $private): Response
    {
        $current = hash_equals($hash, (string) $request->query('v'));

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
            'ETag' => '"'.$hash.'"',
            'Vary' => 'Cookie',
            // A copy is kept for a year only when the address names these exact
            // colors. An out-of-date address gets the current colors, uncached.
            'Cache-Control' => $current ? ($private ? 'private' : 'public').', max-age=31536000, immutable' : 'no-store',
        ]);
    }

    /**
     * The choices of the "For everyone" theme list: value => label.
     *
     * @return array<string, string>
     */
    private function everyoneChoices(CustomTheme $custom, bool $omarchy): array
    {
        $choices = [];

        foreach (Palettes::keys() as $key) {
            // Short, and the same whatever the product is called: with the product's name in it, a longer
            // name than "Anvil Books" was wider than the list's box on a 320 px phone.
            $choices[$key] = Palettes::label($key).($key === Palettes::default() ? ' (the default)' : '');
        }

        $choices[Palettes::CONTRAST] = Palettes::label(Palettes::CONTRAST);
        $choices[Palettes::TERMINAL] = Palettes::label(Palettes::TERMINAL).' (dark only)';
        $choices[Palettes::HEARTH] = Palettes::label(Palettes::HEARTH).' (dark only)';
        $choices[Palettes::CUSTOM] = 'Custom: my colors ('.$custom->accent.')';

        if ($omarchy) {
            $choices[Palettes::OMARCHY] = Palettes::label(Palettes::OMARCHY);
        }

        return $choices;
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
            'tone.required' => 'Choose cool, neutral or warm for the page tone.',
            'tone.in' => 'Choose cool, neutral or warm for the page tone.',
            'heading.required' => 'Choose one of the listed heading fonts.',
            'heading.in' => 'Choose one of the listed heading fonts.',
            'corners.required' => 'Choose square, soft or round corners.',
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
     * @return array{light: array<string, string>, dark: array<string, string>, adjustments: list<string>, only: string|null}|null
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
