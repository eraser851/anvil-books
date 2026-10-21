<?php

namespace Anvil\Ui;

/**
 * How the page should look for this request: the light/dark mode, the palette,
 * and the custom colors if the custom palette is chosen.
 *
 * The values come from cookies. Anything unknown or broken falls back to the
 * defaults, so a bad cookie can never produce a page with no colors.
 */
final class Appearance
{
    /** Cookie holding light, dark or system. Written by the page script and by the server. */
    public const THEME_COOKIE = 'anvil_theme';

    /** Cookie holding a palette key or "custom". */
    public const PALETTE_COOKIE = 'anvil_palette';

    /** Cookie holding the heading font key (see Fonts::HEADINGS). */
    public const FONT_HEADING_COOKIE = 'anvil_font_heading';

    /** Cookie holding the body font key (see Fonts::BODIES). */
    public const FONT_BODY_COOKIE = 'anvil_font_body';

    /** Encrypted cookie holding the custom theme choices. Only the server reads it. */
    public const CUSTOM_COOKIE = 'anvil_custom';

    /** How long the cookies last, in days. */
    public const COOKIE_DAYS = 365;

    /** @var list<string> */
    public const MODES = ['light', 'dark', 'system'];

    /**
     * @param  string  $mode  light, dark or system: what the person chose
     * @param  string  $theme  light or dark: what the server renders in data-theme
     * @param  string  $palette  a palette key, "contrast" or "custom"
     * @param  CustomTheme|null  $saved  the custom choices stored in the cookie, if valid
     * @param  string  $fontHeading  a key of Fonts::HEADINGS
     * @param  string  $fontBody  a key of Fonts::BODIES
     * @param  string|null  $installAccent  the accent the install chose in Settings > Branding, as "#rrggbb", or null to use config('anvil.accent')
     */
    public function __construct(
        public readonly string $mode,
        public readonly string $theme,
        public readonly string $palette,
        public readonly ?CustomTheme $saved,
        public readonly string $fontHeading = Fonts::DEFAULT_HEADING,
        public readonly string $fontBody = Fonts::DEFAULT_BODY,
        public readonly ?string $installAccent = null,
    ) {}

    /**
     * @param  mixed  $themeCookie  the anvil_theme cookie
     * @param  mixed  $paletteCookie  the anvil_palette cookie
     * @param  mixed  $customCookie  the decrypted anvil_custom cookie
     * @param  mixed  $fontHeadingCookie  the anvil_font_heading cookie
     * @param  mixed  $fontBodyCookie  the anvil_font_body cookie
     * @param  mixed  $installAccent  the accent saved in Settings > Branding; anything that is not a hex color is ignored
     */
    public static function resolve(
        mixed $themeCookie,
        mixed $paletteCookie,
        mixed $customCookie,
        mixed $fontHeadingCookie = null,
        mixed $fontBodyCookie = null,
        mixed $installAccent = null,
    ): self {
        $mode = is_string($themeCookie) && in_array($themeCookie, self::MODES, true)
            ? $themeCookie
            : self::defaultMode();

        // The server cannot know the system setting, so "system" renders light.
        // The page script corrects it before the first paint.
        $theme = $mode === 'dark' ? 'dark' : 'light';

        $saved = CustomTheme::fromJson($customCookie);

        $palette = is_string($paletteCookie) ? $paletteCookie : '';

        if ($palette === Palettes::CUSTOM) {
            $palette = $saved !== null ? Palettes::CUSTOM : Palettes::default();
        } elseif (! Palettes::has($palette)) {
            $palette = Palettes::default();
        }

        return new self(
            $mode,
            $theme,
            $palette,
            $saved,
            Fonts::heading($fontHeadingCookie),
            Fonts::body($fontBodyCookie),
            Color::isHex($installAccent) ? Color::normalize($installAccent) : null,
        );
    }

    /** The mode used when the person has not chosen one. */
    public static function defaultMode(): string
    {
        $mode = config('anvil.theme');

        return is_string($mode) && in_array($mode, self::MODES, true) ? $mode : 'system';
    }

    /**
     * The choices a first custom theme starts from: the install's own accent.
     *
     * That is the accent chosen in Settings > Branding when there is one, and
     * otherwise the default from config('anvil.accent') (ANVIL_ACCENT).
     *
     * @param  string|null  $installAccent  the accent chosen in Settings > Branding
     */
    public static function seedCustom(?string $installAccent = null): CustomTheme
    {
        $accent = $installAccent;

        if (! is_string($accent) || ! Color::isHex($accent)) {
            $accent = config('anvil.accent');
        }

        return CustomTheme::make(is_string($accent) && Color::isHex($accent) ? $accent : '#1d5fbf');
    }

    /** The custom choices to show in a form: the saved ones, or the seed. */
    public function formCustom(): CustomTheme
    {
        return $this->saved ?? self::seedCustom($this->installAccent);
    }

    /** Whether the page uses the custom palette. */
    public function usesCustom(): bool
    {
        return $this->palette === Palettes::CUSTOM && $this->saved !== null;
    }

    /** Whether any custom choices have been saved. */
    public function hasSavedCustom(): bool
    {
        return $this->saved !== null;
    }

    /** The fingerprint of the saved custom choices, or null if there are none. */
    public function customHash(): ?string
    {
        return $this->saved?->hash();
    }
}
