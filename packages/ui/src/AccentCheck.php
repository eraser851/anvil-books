<?php

namespace Anvil\Ui;

/**
 * Whether a color can be the install's accent color.
 *
 * The accent is the color a person's first Custom theme starts from, and the
 * Custom theme guarantees that every pair of colors passes the contrast checks
 * in {@see Contrast}. It does that by moving a color that fails: lightness is
 * stepped until it passes, and the Appearance page says so ("Adjusted so text
 * stays readable"). An accent that needed that in light mode, where it is the
 * color of links and buttons on a white page, is too light to be used as it is,
 * so it is refused here, with the closest color that works.
 *
 * Needing a lighter color in dark mode is normal for any brand color, so that
 * adjustment does not count.
 *
 * It uses the same derivation as the Custom theme, so what is accepted here is
 * what the Appearance page would show unchanged in light mode.
 */
final class AccentCheck
{
    /**
     * Why this color cannot be the accent, as a sentence for the person who
     * chose it, or null when it can.
     */
    public static function problem(string $accent): ?string
    {
        if (! Color::isHex($accent)) {
            return 'The accent color must be a hex value like #1d5fbf.';
        }

        $chosen = Color::normalize($accent);
        $theme = ThemeDeriver::derive($chosen);

        if ($theme->usedFallback || $theme->failures() !== []) {
            return 'This color cannot be made readable. Choose another one.';
        }

        if ($theme->light['accent'] !== $chosen) {
            return 'This color does not have enough contrast to be read as links and buttons on a light page. '
                .'The closest color that does is '.$theme->light['accent'].'. Use it, or choose a darker color.';
        }

        return null;
    }
}
