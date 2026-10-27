<?php

namespace Anvil\Ui;

/**
 * How the page should look for this request: the light/dark mode, the palette,
 * the fonts, and the custom colors if the custom palette is chosen.
 *
 * A person's own choices come from cookies and win in the browser they were made
 * in. What they have not chosen comes from the look for everyone (EveryoneLook:
 * the owner's choice in Settings, then the environment, then the product).
 * Anything unknown or broken falls back, so a bad cookie can never produce a page
 * with no colors.
 *
 * Terminal and Hearth are dark only, and Follow Omarchy is the Omarchy theme's own
 * light or dark: with one of them the page is drawn in that mode ($lockedMode),
 * while the person's own mode is kept ($mode) and comes back with another theme.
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

    /** Where the Custom colors of the page come from: the person's own cookie, or the look for everyone. */
    public const CUSTOM_OWN = 'own';

    public const CUSTOM_EVERYONE = 'everyone';

    /**
     * @param  string  $mode  light, dark or system: what the person chose (or the look for everyone's)
     * @param  string  $theme  light or dark: what the server renders in data-theme
     * @param  string  $palette  a palette key, "contrast", "custom" or "omarchy"
     * @param  CustomTheme|null  $saved  the person's own custom choices stored in the cookie, if valid
     * @param  string  $fontHeading  a key of Fonts::HEADINGS
     * @param  string  $fontBody  a key of Fonts::BODIES
     * @param  string|null  $installAccent  the accent the install chose in Settings > Branding, as "#rrggbb", or null to use config('anvil.accent')
     * @param  EveryoneLook|null  $everyone  the look for everyone (null: the configured defaults)
     * @param  string|null  $customSource  own or everyone: whose Custom colors the page uses, when it uses Custom
     * @param  OmarchyLook|null  $omarchy  the Omarchy theme the page follows, when it does
     * @param  string|null  $lockedMode  dark or light when the palette has one mode only
     * @param  bool  $ownChoices  whether the person has made choices of their own in this browser
     */
    public function __construct(
        public readonly string $mode,
        public readonly string $theme,
        public readonly string $palette,
        public readonly ?CustomTheme $saved,
        public readonly string $fontHeading = Fonts::DEFAULT_HEADING,
        public readonly string $fontBody = Fonts::DEFAULT_BODY,
        public readonly ?string $installAccent = null,
        public readonly ?EveryoneLook $everyone = null,
        public readonly ?string $customSource = null,
        public readonly ?OmarchyLook $omarchy = null,
        public readonly ?string $lockedMode = null,
        public readonly bool $ownChoices = false,
    ) {}

    /**
     * @param  mixed  $themeCookie  the anvil_theme cookie
     * @param  mixed  $paletteCookie  the anvil_palette cookie
     * @param  mixed  $customCookie  the decrypted anvil_custom cookie
     * @param  mixed  $fontHeadingCookie  the anvil_font_heading cookie
     * @param  mixed  $fontBodyCookie  the anvil_font_body cookie
     * @param  mixed  $installAccent  the accent saved in Settings > Branding; anything that is not a hex color is ignored
     * @param  EveryoneLook|null  $everyone  the look for everyone; null for the configured defaults
     * @param  OmarchyLook|null  $omarchy  the current Omarchy theme, when it is offered and can be read
     */
    public static function resolve(
        mixed $themeCookie,
        mixed $paletteCookie,
        mixed $customCookie,
        mixed $fontHeadingCookie = null,
        mixed $fontBodyCookie = null,
        mixed $installAccent = null,
        ?EveryoneLook $everyone = null,
        ?OmarchyLook $omarchy = null,
    ): self {
        $everyone ??= EveryoneLook::fromSaved([]);

        $ownMode = is_string($themeCookie) && in_array($themeCookie, self::MODES, true);
        $mode = $ownMode ? $themeCookie : $everyone->mode;

        $saved = CustomTheme::fromJson($customCookie);

        $palette = null;
        $customSource = null;
        $ownPalette = false;

        // The person's own palette, when it can be shown.
        if (is_string($paletteCookie)) {
            if ($paletteCookie === Palettes::CUSTOM && $saved !== null) {
                [$palette, $customSource, $ownPalette] = [Palettes::CUSTOM, self::CUSTOM_OWN, true];
            } elseif ($paletteCookie === Palettes::OMARCHY && $omarchy !== null) {
                [$palette, $ownPalette] = [Palettes::OMARCHY, true];
            } elseif (Palettes::has($paletteCookie)) {
                [$palette, $ownPalette] = [$paletteCookie, true];
            }
        }

        // Otherwise the look for everyone's, then the configured default.
        if ($palette === null) {
            if ($everyone->palette === Palettes::CUSTOM && $everyone->custom !== null) {
                [$palette, $customSource] = [Palettes::CUSTOM, self::CUSTOM_EVERYONE];
            } elseif ($everyone->palette === Palettes::OMARCHY) {
                $palette = $omarchy !== null ? Palettes::OMARCHY : Palettes::default();
            } elseif (Palettes::has($everyone->palette)) {
                $palette = $everyone->palette;
            } else {
                $palette = Palettes::default();
            }
        }

        $lockedMode = match (true) {
            Palettes::isDarkOnly($palette) => 'dark',
            $palette === Palettes::OMARCHY && $omarchy !== null => $omarchy->mode(),
            default => null,
        };

        // The server cannot know the system setting, so "system" renders light.
        // The page script corrects it before the first paint.
        $theme = $lockedMode ?? ($mode === 'dark' ? 'dark' : 'light');

        $ownHeading = is_string($fontHeadingCookie) && isset(Fonts::HEADINGS[$fontHeadingCookie]);
        $ownBody = is_string($fontBodyCookie) && isset(Fonts::BODIES[$fontBodyCookie]);

        return new self(
            $mode,
            $theme,
            $palette,
            $saved,
            $ownHeading ? $fontHeadingCookie : $everyone->fontHeading,
            $ownBody ? $fontBodyCookie : $everyone->fontBody,
            Color::isHex($installAccent) ? Color::normalize($installAccent) : null,
            $everyone,
            $customSource,
            $palette === Palettes::OMARCHY ? $omarchy : null,
            $lockedMode,
            $ownMode || $ownPalette || $ownHeading || $ownBody,
        );
    }

    /** The mode used when the person has not chosen one and the owner has not set one for everyone. */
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

    /** The Custom colors the page is drawn with, or null when it does not use Custom. */
    public function pageCustom(): ?CustomTheme
    {
        return match ($this->customSource) {
            self::CUSTOM_OWN => $this->saved,
            self::CUSTOM_EVERYONE => $this->everyone?->custom,
            default => null,
        };
    }

    /** Whether the page uses the custom palette. */
    public function usesCustom(): bool
    {
        return $this->palette === Palettes::CUSTOM && $this->pageCustom() !== null;
    }

    /** Whether any custom choices of the person's own have been saved. */
    public function hasSavedCustom(): bool
    {
        return $this->saved !== null;
    }

    /** The fingerprint of the person's own saved custom choices, or null if there are none. */
    public function customHash(): ?string
    {
        return $this->saved?->hash();
    }

    /** Whether the page follows Omarchy. */
    public function followsOmarchy(): bool
    {
        return $this->palette === Palettes::OMARCHY && $this->omarchy !== null;
    }
}
