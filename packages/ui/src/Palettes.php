<?php

namespace Anvil\Ui;

/**
 * The theme palettes: the twelve themes from config/anvil.php, the high-contrast
 * option, the two dark-only presets (Terminal and Hearth), the custom palette,
 * and Follow Omarchy where it is offered.
 */
final class Palettes
{
    /** The accessibility option. It is not one of the twelve themes. */
    public const CONTRAST = 'contrast';

    /** The person's own colors, made by {@see ThemeDeriver}. */
    public const CUSTOM = 'custom';

    /** A preset: dark only, monospace for numbers and labels. Never a product's default. */
    public const TERMINAL = 'terminal';

    /** A preset: a warm dark, dark only. Never a product's default. */
    public const HEARTH = 'hearth';

    /** The desktop's Omarchy theme, made readable (see Omarchy). Linux desktop installs only. */
    public const OMARCHY = 'omarchy';

    /** The presets that have one mode only: choosing one fixes the mode at dark. */
    public const DARK_ONLY = [self::TERMINAL, self::HEARTH];

    /**
     * What each palette is called and what it starts from when it is used as
     * the "Start from" choice for a custom theme. The colors are the ones in
     * tokens.css (a test keeps the two in step).
     *
     * @var array<string, array{label: string, description: string, accent?: string, sidebar?: string, tone?: string, heading?: string, corners?: string}>
     */
    private const DETAILS = [
        'harbor' => [
            'label' => 'Harbor',
            'description' => 'Deep navy and cobalt on crisp white. Calm and classic.',
            'accent' => '#1d5fbf', 'sidebar' => '#0b2a4f', 'tone' => 'cool', 'heading' => 'inter', 'corners' => 'soft',
        ],
        'fern' => [
            'label' => 'Fern',
            'description' => 'Forest green on warm cream paper with a spruce accent, and serif headings. Quiet and editorial.',
            'accent' => '#196468', 'sidebar' => '#1d3a2b', 'tone' => 'warm', 'heading' => 'source-serif-4', 'corners' => 'soft',
        ],
        'clay' => [
            'label' => 'Clay',
            'description' => 'Terracotta and sand with a deep teal accent, and soft rounded corners. Warm and earthy.',
            'accent' => '#1c7289', 'sidebar' => '#3b2219', 'tone' => 'warm', 'heading' => 'inter', 'corners' => 'round',
        ],
        'glacier' => [
            'label' => 'Glacier',
            'description' => 'Ice blue and teal with a light, frosted sidebar and sharp corners. Airy and minimal.',
            'accent' => '#0a6d82', 'sidebar' => '#e9f1f5', 'tone' => 'cool', 'heading' => 'inter', 'corners' => 'square',
        ],
        'orchid' => [
            'label' => 'Orchid',
            'description' => 'Plum and violet on a blush page. Bold and creative.',
            'accent' => '#7a39b2', 'sidebar' => '#3a1748', 'tone' => 'neutral', 'heading' => 'montserrat', 'corners' => 'soft',
        ],
        'volt' => [
            'label' => 'Volt',
            'description' => 'Black, white and electric lime, with monospaced headings and square corners. Technical and sharp.',
            'accent' => '#1c1c1c', 'sidebar' => '#111111', 'tone' => 'neutral', 'heading' => 'jetbrains-mono', 'corners' => 'square',
        ],
        'saffron' => [
            'label' => 'Saffron',
            'description' => 'Gold and ivory with an indigo accent, a sunny parchment sidebar and serif headings. Bright and optimistic.',
            'accent' => '#5d5dbf', 'sidebar' => '#f3e7c4', 'tone' => 'warm', 'heading' => 'source-serif-4', 'corners' => 'soft',
        ],
        'lagoon' => [
            'label' => 'Lagoon',
            'description' => 'Deep teal with a sea-blue accent on a mint-white page. Fresh and friendly.',
            'accent' => '#166ab1', 'sidebar' => '#0f3d3a', 'tone' => 'cool', 'heading' => 'montserrat', 'corners' => 'round',
        ],
        'claret' => [
            'label' => 'Claret',
            'description' => 'Burgundy on a blush page, with a wine-dark sidebar and serif headings. Rich and composed.',
            'accent' => '#7e3546', 'sidebar' => '#2a0e16', 'tone' => 'neutral', 'heading' => 'source-serif-4', 'corners' => 'soft',
        ],
        'pewter' => [
            'label' => 'Pewter',
            'description' => 'Silver, graphite and near-black, with no color but the states. Plain and exact.',
            'accent' => '#5a5c60', 'sidebar' => '#131416', 'tone' => 'neutral', 'heading' => 'inter', 'corners' => 'square',
        ],
        'lichen' => [
            'label' => 'Lichen',
            'description' => 'Olive green on warm ivory, with a pale sage sidebar and rounded corners. Soft and natural.',
            'accent' => '#68734a', 'sidebar' => '#e6e8d3', 'tone' => 'warm', 'heading' => 'montserrat', 'corners' => 'soft',
        ],
        'linen' => [
            'label' => 'Linen',
            'description' => 'Undyed cloth and warm brown ink with a denim accent, a flax sidebar and serif headings. Warm and unhurried.',
            'accent' => '#345c7d', 'sidebar' => '#ece2d3', 'tone' => 'warm', 'heading' => 'source-serif-4', 'corners' => 'soft',
        ],
        self::CONTRAST => [
            'label' => 'High contrast',
            'description' => 'Strong text and borders for the clearest reading.',
        ],
        self::TERMINAL => [
            'label' => 'Terminal',
            'description' => 'Deep blue-black with a periwinkle accent; numbers, labels and pills in monospace.',
            'accent' => '#86a6ff', 'sidebar' => '#0a0d20', 'tone' => 'cool', 'heading' => 'inter', 'corners' => 'square',
        ],
        self::HEARTH => [
            'label' => 'Hearth',
            'description' => 'Warm charcoal with an amber accent. Quiet and low-glare.',
            'accent' => '#e9a15c', 'sidebar' => '#120f0c', 'tone' => 'warm', 'heading' => 'inter', 'corners' => 'soft',
        ],
        self::OMARCHY => [
            'label' => 'Follow Omarchy',
            'description' => 'Your desktop\'s Omarchy theme, made readable. It changes when your Omarchy theme does.',
        ],
        self::CUSTOM => [
            'label' => 'Custom',
            'description' => 'Your own accent, sidebar, tone, heading font and corners.',
        ],
    ];

    /**
     * The keys of the twelve themes, in display order.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_values((array) config('anvil.palettes'));
    }

    /**
     * The twelve themes, the high-contrast option and the two presets: every
     * palette that has a stylesheet in tokens.css.
     *
     * @return list<string>
     */
    public static function shipped(): array
    {
        return [...self::keys(), self::CONTRAST, self::TERMINAL, self::HEARTH];
    }

    /**
     * The themes a Custom theme can start from: the twelve and the two presets.
     *
     * @return list<string>
     */
    public static function startingPoints(): array
    {
        return [...self::keys(), self::TERMINAL, self::HEARTH];
    }

    /** Whether the palette has one mode only (dark): Terminal and Hearth. Follow Omarchy is the Omarchy theme's own. */
    public static function isDarkOnly(string $key): bool
    {
        return in_array($key, self::DARK_ONLY, true);
    }

    /**
     * The palette used when no choice has been made, before the owner's choice for
     * everyone: the environment's (ANVIL_PALETTE), else the product's. Anything
     * that is not a shipped palette gives Harbor's place to the first of the twelve.
     */
    public static function default(): string
    {
        $palette = config('anvil.palette');

        if (is_string($palette) && self::has($palette)) {
            return $palette;
        }

        return self::keys()[0] ?? 'harbor';
    }

    /** Whether the given key is one of the twelve themes or the high-contrast option. */
    public static function has(string $key): bool
    {
        return in_array($key, self::shipped(), true);
    }

    /** The name shown to people, for example "Harbor". */
    public static function label(string $key): string
    {
        return self::DETAILS[$key]['label'] ?? ucfirst($key);
    }

    /** One line about the palette. */
    public static function description(string $key): string
    {
        return self::DETAILS[$key]['description'] ?? '';
    }

    /**
     * The choices that make a custom theme look like the given theme.
     * Null for the high-contrast option and for unknown keys.
     */
    public static function startingPoint(string $key): ?CustomTheme
    {
        $details = self::DETAILS[$key] ?? null;

        if ($details === null || ! isset($details['accent'])) {
            return null;
        }

        return CustomTheme::make(
            $details['accent'],
            $details['sidebar'] ?? null,
            $details['tone'] ?? 'neutral',
            $details['heading'] ?? 'inter',
            $details['corners'] ?? 'soft',
        );
    }
}
