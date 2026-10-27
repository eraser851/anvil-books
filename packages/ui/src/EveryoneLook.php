<?php

namespace Anvil\Ui;

/**
 * The look for everyone: the install's own theme, mode and fonts, used on the
 * sign-in and setup pages and by anyone who has not chosen their own in their
 * browser. Each part comes from the first of these that sets it (the same
 * precedence as Branding): the owner's choice in Settings (appearance.json, see
 * InstallAppearance), then the environment (ANVIL_PALETTE, ANVIL_THEME), then
 * product.json.
 */
final class EveryoneLook
{
    /**
     * @param  string  $palette  a shipped palette, "custom" (with $custom) or "omarchy"
     * @param  string  $mode  light, dark or system
     * @param  bool  $saved  whether anything of it comes from the owner's choice in Settings
     */
    public function __construct(
        public readonly string $palette,
        public readonly string $mode,
        public readonly string $fontHeading,
        public readonly string $fontBody,
        public readonly ?CustomTheme $custom = null,
        public readonly bool $saved = false,
    ) {}

    /** The look for everyone, from what the install saved (or nothing) over the configured defaults. */
    public static function current(): self
    {
        $saved = app()->bound(InstallAppearance::class) ? app(InstallAppearance::class)->read() : [];

        return self::fromSaved($saved);
    }

    /**
     * @param  array<string, mixed>  $saved  what InstallAppearance::read() gives
     */
    public static function fromSaved(array $saved): self
    {
        $custom = is_array($saved['custom'] ?? null) ? CustomTheme::fromArray($saved['custom']) : null;

        $palette = $saved['palette'] ?? null;

        if (! is_string($palette)
            || ! (Palettes::has($palette) || ($palette === Palettes::CUSTOM && $custom !== null) || $palette === Palettes::OMARCHY)) {
            $palette = Palettes::default();
        }

        $mode = $saved['theme'] ?? null;

        return new self(
            $palette,
            is_string($mode) && in_array($mode, Appearance::MODES, true) ? $mode : Appearance::defaultMode(),
            Fonts::heading($saved['font_heading'] ?? null),
            Fonts::body($saved['font_body'] ?? null),
            $palette === Palettes::CUSTOM ? $custom : null,
            $saved !== [],
        );
    }

    /**
     * The look in words, as the Appearance page shows it: "Harbor, follow the
     * device, the theme's own heading font, Inter for body text."
     */
    public function describe(): string
    {
        $palette = match (true) {
            $this->palette === Palettes::CUSTOM && $this->custom !== null => 'Custom ('.$this->custom->accent.')',
            default => Palettes::label($this->palette),
        };

        $mode = ['light' => 'light', 'dark' => 'dark', 'system' => 'follow the device'][$this->mode];

        $heading = $this->fontHeading === Fonts::THEME
            ? "the theme's own heading font"
            : Fonts::HEADINGS[$this->fontHeading].' for headings';

        return $palette.', '.$mode.', '.$heading.', '.Fonts::BODIES[$this->fontBody].' for body text.';
    }

    /** A fingerprint of the Custom choices for everyone, or null when the look is not Custom. */
    public function customHash(): ?string
    {
        return $this->custom?->hash();
    }
}
