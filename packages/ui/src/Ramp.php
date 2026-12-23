<?php

namespace Anvil\Ui;

/**
 * The accent ramp: nine steps of one accent, --accent-100 to --accent-900, and
 * the three sidebar colors that sit beside it.
 *
 * Each step has a job it can always do, in both modes:
 *
 *   100  the tint behind selected rows: body text at 7:1, secondary text and
 *        links at 4.5:1 on it;
 *   200  the tint under the pointer: body text at 4.5:1 on it, and in dark mode
 *        TINT_ON_CARD from the card, so the row can be told from the others;
 *   700  indicators (meters, chart lines, a current marker): 3:1 on the page
 *        and the card;
 *   800  the focus outline (--focus) and accent text: 4.5:1 on the page and the
 *        card, 3:1 on the tints;
 *   900  the strongest: 7:1 on the card.
 *
 * 100 sits nearest the page and 900 farthest from it in both modes, so in dark
 * mode 100 is the deepest shade. A token therefore means the same job in either
 * mode.
 *
 * How the steps are made:
 *
 * 1. Each step takes a fixed OKLCH lightness (TARGET), the accent's hue and a
 *    share of its chroma (CHROMA), lowered further where the screen cannot show it.
 * 2. The step whose target is nearest the accent's own lightness is the accent
 *    itself, so a theme's color is always in its ramp (the "anchor").
 * 3. Each job above is enforced with the Custom theme's rule (see ThemeDeriver):
 *    a step that fails moves its lightness, hue and chroma kept, until it passes
 *    with a margin. 100 and 200 move toward the page color, 700 to 900 away
 *    from it. The anchor is never moved when it already does its job.
 * 4. Order is kept: every step is at least MIN_GAP further from the page than
 *    the one before it.
 *
 * The sidebar colors: --sidebar-accent is the ramp step nearest the accent (in
 * lightness) that reaches 4.5:1 on the sidebar with the margin (else the nearest
 * that reaches 4.5:1, else the sidebar's own text color); --sidebar-warning and
 * --sidebar-danger are the status colors moved, hue kept, until they reach 4.5:1
 * on the sidebar. The split sign-in's panel and the sidebar's backup line use them.
 *
 * Plain arithmetic: the same tokens always give the same ramp.
 */
final class Ramp
{
    /** @var list<int> */
    public const STEPS = [100, 200, 300, 400, 500, 600, 700, 800, 900];

    /** OKLCH lightness of each step, 100 to 900, per mode. */
    public const TARGET = [
        'light' => [0.975, 0.94, 0.88, 0.79, 0.69, 0.59, 0.50, 0.41, 0.32],
        'dark' => [0.25, 0.30, 0.37, 0.46, 0.56, 0.66, 0.75, 0.84, 0.92],
    ];

    /** How much of the accent's chroma each step keeps: the tints and the deepest shades carry less. */
    public const CHROMA = [
        'light' => [0.25, 0.42, 0.62, 0.82, 0.96, 1, 1, 0.9, 0.75],
        'dark' => [0.4, 0.5, 0.65, 0.82, 0.96, 1, 1, 0.82, 0.55],
    ];

    /** The smallest lightness gap kept between neighbouring steps after a step moves. */
    public const MIN_GAP = 0.03;

    /** In dark mode, how far step 200 stands from the card at least (a contrast ratio); every theme but Lichen and Linen already did. */
    public const TINT_ON_CARD = 1.23;

    /** The tokens this class adds to a theme, in the order they are written. */
    public const TOKENS = [
        'accent-100', 'accent-200', 'accent-300', 'accent-400', 'accent-500',
        'accent-600', 'accent-700', 'accent-800', 'accent-900',
        'focus', 'sidebar-accent', 'sidebar-warning', 'sidebar-danger',
    ];

    /** What --focus is: a step of the ramp, by reference, so it follows the ramp it sits beside. */
    public const FOCUS = 'var(--accent-800)';

    /**
     * Everything the ramp adds to one mode of a theme: the nine steps, --focus and
     * the three sidebar colors.
     *
     * @param  array<string, string>  $tokens  the theme's tokens for this mode (the 16 of Contrast::CHECKS at least)
     * @param  'light'|'dark'  $mode  which way "away from the page" is
     * @return array<string, string>
     */
    public static function tokens(array $tokens, string $mode): array
    {
        $steps = self::steps($tokens, $mode);

        return [
            ...$steps,
            'focus' => self::FOCUS,
            'sidebar-accent' => self::sidebarAccent($tokens, $steps),
            'sidebar-warning' => self::sidebarStatus($tokens, 'warning'),
            'sidebar-danger' => self::sidebarStatus($tokens, 'danger'),
        ];
    }

    /**
     * The nine steps for one mode, as accent-100 => #rrggbb ... accent-900.
     *
     * @param  array<string, string>  $tokens
     * @param  'light'|'dark'  $mode
     * @return array<string, string>
     */
    public static function steps(array $tokens, string $mode): array
    {
        $mode = $mode === 'dark' ? 'dark' : 'light';
        $accent = Color::normalize($tokens['accent']);
        [$accentL, $accentC, $accentH] = Color::fromHex($accent)->toOklch();

        $target = self::TARGET[$mode];
        $share = self::CHROMA[$mode];

        // The direction that moves away from the page: darker in light mode, lighter in dark mode.
        $away = $mode === 'light' ? -1 : 1;

        $steps = [];

        foreach ($target as $i => $lightness) {
            $steps[$i] = Color::fromOklch($lightness, $accentC * $share[$i], $accentH)->hex();
        }

        $anchor = 0;

        foreach ($target as $i => $lightness) {
            if (abs($lightness - $accentL) < abs($target[$anchor] - $accentL)) {
                $anchor = $i;
            }
        }

        $steps[$anchor] = $accent;

        $all = static function () use (&$steps, $tokens): array {
            $merged = $tokens;

            foreach (self::STEPS as $i => $step) {
                $merged['accent-'.$step] = $steps[$i];
            }

            return $merged;
        };

        // 100 and 200: toward the page until the text on them passes.
        $tint = static function (int $i, array $rules) use (&$steps, $all, $away): void {
            $steps[$i] = ThemeDeriver::seekColor(
                $steps[$i],
                -$away,
                static function (string $c, float $m) use ($rules, $all): bool {
                    $colors = $all();

                    foreach ($rules as [$foreground, $minimum]) {
                        if (! Contrast::meets($colors[$foreground], $c, $minimum + $m)) {
                            return false;
                        }
                    }

                    return true;
                },
            );
        };

        $tint(0, [['ink', 7.0], ['muted', 4.5], ['accent', 4.5]]);
        $tint(1, [['ink', 4.5]]);

        // 200 in dark mode: away from the page until it can be told from the card, never past the text on it.
        if ($mode === 'dark') {
            $steps[1] = ThemeDeriver::seekColor(
                $steps[1],
                $away,
                static fn (string $c, float $m): bool => Contrast::meets($c, $tokens['paper'], self::TINT_ON_CARD) || ! Contrast::meets($tokens['ink'], $c, 4.6),
            );
        }

        // 700 to 900: away from the page until they pass on the page, the card and the tints.
        $deep = static function (int $i, array $rules) use (&$steps, $all, $away, $anchor): void {
            $passes = static function (string $c, float $m) use ($rules, $all): bool {
                $colors = $all();

                foreach ($rules as [$background, $minimum]) {
                    if (! Contrast::meets($c, $colors[$background], $minimum + $m)) {
                        return false;
                    }
                }

                return true;
            };

            if ($i === $anchor && $passes($steps[$i], 0.0)) {
                return;
            }

            $steps[$i] = ThemeDeriver::seekColor($steps[$i], $away, $passes);
        };

        $deep(6, [['paper', 3.0], ['surface', 3.0]]);
        $deep(7, [['paper', 4.5], ['surface', 4.5], ['accent-100', 3.0], ['accent-soft', 3.0]]);
        $deep(8, [['paper', 7.0]]);

        // Order: each step at least MIN_GAP further from the page than the one before.
        for ($i = 1; $i < 9; $i++) {
            [$previous] = Color::fromHex($steps[$i - 1])->toOklch();
            [$lightness, $chroma, $hue] = Color::fromHex($steps[$i])->toOklch();

            $tooClose = $away < 0 ? $lightness > $previous - self::MIN_GAP : $lightness < $previous + self::MIN_GAP;

            if ($tooClose && $i !== $anchor) {
                $steps[$i] = Color::fromOklch($previous + $away * self::MIN_GAP, $chroma, $hue)->hex();
            }
        }

        $named = [];

        foreach (self::STEPS as $i => $step) {
            $named['accent-'.$step] = $steps[$i];
        }

        return $named;
    }

    /**
     * The ramp step nearest the accent in lightness that reaches 4.5:1 on the
     * sidebar with the margin; else the nearest that reaches 4.5:1; else the
     * sidebar's own text color.
     *
     * @param  array<string, string>  $tokens
     * @param  array<string, string>  $steps
     */
    public static function sidebarAccent(array $tokens, array $steps): string
    {
        [$accentL] = Color::fromHex($tokens['accent'])->toOklch();

        $order = array_values($steps);

        usort($order, static fn (string $x, string $y): int => abs(Color::fromHex($x)->toOklch()[0] - $accentL) <=> abs(Color::fromHex($y)->toOklch()[0] - $accentL));

        foreach ([4.5 + ThemeDeriver::MARGIN, 4.5] as $minimum) {
            foreach ($order as $color) {
                if (Contrast::meets($color, $tokens['sidebar'], $minimum)) {
                    return $color;
                }
            }
        }

        return Color::normalize($tokens['sidebar-ink']);
    }

    /**
     * A status color (warning or danger) moved, hue kept, until it reaches 4.5:1 on
     * the sidebar. The status colors are checked on the card; a light-mode warning
     * is often brown, which would vanish on a dark sidebar.
     *
     * @param  array<string, string>  $tokens
     */
    public static function sidebarStatus(array $tokens, string $key): string
    {
        $sidebar = $tokens['sidebar'];
        $direction = Color::fromHex($sidebar)->luminance() < 0.179 ? 1 : -1;

        return ThemeDeriver::seekColor(
            Color::normalize($tokens[$key]),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $sidebar, 4.5 + $m),
        );
    }
}
