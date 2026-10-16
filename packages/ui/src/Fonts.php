<?php

namespace Anvil\Ui;

/**
 * The font choices in Settings > Appearance. They work with every theme.
 *
 * Each choice is a key. The server writes the keys on the page as
 * data-font-heading and data-font-body, and fonts.css turns them into the
 * --font-heading and --font-body variables. All fonts are self-hosted.
 */
final class Fonts
{
    /** Headings follow the theme's own font unless a font is picked. */
    public const THEME = 'theme';

    public const DEFAULT_HEADING = self::THEME;

    public const DEFAULT_BODY = 'inter';

    /**
     * Heading fonts: key => name shown to people.
     *
     * @var array<string, string>
     */
    public const HEADINGS = [
        self::THEME => "The theme's own font",
        'inter' => 'Inter',
        'montserrat' => 'Montserrat',
        'source-serif-4' => 'Source Serif 4',
        'jetbrains-mono' => 'JetBrains Mono',
    ];

    /**
     * Body fonts: key => name shown to people. JetBrains Mono is for headings only.
     *
     * @var array<string, string>
     */
    public const BODIES = [
        'inter' => 'Inter',
        'source-serif-4' => 'Source Serif 4',
        'system' => 'System font',
        'atkinson' => 'Atkinson Hyperlegible',
    ];

    /** The heading font key to use for a value from a cookie or form; unknown values give the default. */
    public static function heading(mixed $value): string
    {
        return is_string($value) && isset(self::HEADINGS[$value]) ? $value : self::DEFAULT_HEADING;
    }

    /** The body font key to use for a value from a cookie or form; unknown values give the default. */
    public static function body(mixed $value): string
    {
        return is_string($value) && isset(self::BODIES[$value]) ? $value : self::DEFAULT_BODY;
    }
}
