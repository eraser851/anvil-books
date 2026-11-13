<?php

namespace Anvil\Ui;

use InvalidArgumentException;

/**
 * WCAG 2.2 contrast math and the list of pairs every theme must pass.
 *
 * A contrast ratio runs from 1:1 (identical colors) to 21:1 (black on white).
 * "ink on paper at 7" means the ink color, used as text on the paper color,
 * must have a ratio of at least 7:1.
 *
 * The theme deriver and the `anvil:contrast` command both use this class, so
 * what the command reports is what the deriver guarantees.
 */
final class Contrast
{
    /**
     * Every pair that must pass, as [text token, background token, minimum ratio].
     * The tokens are the names in tokens.css without the leading dashes.
     *
     * @var list<array{0: string, 1: string, 2: float}>
     */
    public const CHECKS = [
        ['ink', 'paper', 7.0],
        ['ink', 'surface', 7.0],
        ['muted', 'paper', 4.5],
        ['muted', 'surface', 4.5],
        ['heading', 'paper', 4.5],
        ['accent', 'paper', 4.5],
        ['accent', 'surface', 4.5],
        ['accent-ink', 'accent', 4.5],
        ['ink', 'accent-soft', 4.5],
        ['accent', 'accent-soft', 4.5],
        ['sidebar-ink', 'sidebar', 7.0],
        ['sidebar-muted', 'sidebar', 4.5],
        ['sidebar-ink', 'sidebar-active', 4.5],
        ['success', 'paper', 4.5],
        ['warning', 'paper', 4.5],
        ['danger', 'paper', 4.5],
    ];

    /**
     * The focus indicator's pairs (WCAG 1.4.11 and 2.4.7): the outline, --focus
     * (--accent-800), against everything it can sit on, at 3:1. In the sidebar the
     * outline is the sidebar's own text color.
     *
     * @var list<array{0: string, 1: string, 2: float}>
     */
    public const FOCUS_CHECKS = [
        ['focus', 'surface', 3.0],
        ['focus', 'paper', 3.0],
        ['focus', 'accent-soft', 3.0],
        ['focus', 'accent-100', 3.0],
        ['sidebar-ink', 'sidebar', 3.0],
        ['sidebar-ink', 'sidebar-active', 3.0],
    ];

    /**
     * What the accent ramp guarantees (see Ramp): 100 behind selected rows, 200
     * under the pointer, 700 for indicators, 800 for the focus outline and accent
     * text, 900 the strongest.
     *
     * @var list<array{0: string, 1: string, 2: float}>
     */
    public const RAMP_CHECKS = [
        ['ink', 'accent-100', 7.0],
        ['muted', 'accent-100', 4.5],
        ['accent', 'accent-100', 4.5],
        ['ink', 'accent-200', 4.5],
        ['accent-700', 'paper', 3.0],
        ['accent-700', 'surface', 3.0],
        ['accent-800', 'paper', 4.5],
        ['accent-800', 'surface', 4.5],
        ['accent-800', 'accent-100', 3.0],
        ['accent-800', 'accent-soft', 3.0],
        ['accent-900', 'paper', 7.0],
    ];

    /**
     * Text on the sidebar color: the split sign-in's panel (one accent word) and
     * the sidebar's backup line (its warning and danger states).
     *
     * @var list<array{0: string, 1: string, 2: float}>
     */
    public const SIDEBAR_CHECKS = [
        ['sidebar-accent', 'sidebar', 4.5],
        ['sidebar-warning', 'sidebar', 4.5],
        ['sidebar-danger', 'sidebar', 4.5],
    ];

    /**
     * The colors that carry a meaning in every theme: a red, an amber and a green.
     * A theme's accent must not be mistaken for one of them (see hueGaps()).
     *
     * @var list<string>
     */
    public const STATUS_COLORS = ['danger', 'warning', 'success'];

    /**
     * How far apart, in degrees of hue (OKLCH), an accent and each status color
     * must be. The pairs above cannot see this: an accent and a status color are
     * never drawn on each other, so a coral accent beside a red danger color
     * passed every one of them.
     */
    public const MIN_HUE_GAP = 30.0;

    /** Below this chroma (OKLCH) a color has no hue to speak of: black, white or a grey. */
    public const NO_HUE_BELOW = 0.02;

    /**
     * Every pair a theme with the ramp must pass: the 16, the focus pairs, the
     * ramp's and the sidebar's.
     *
     * @return list<array{0: string, 1: string, 2: float}>
     */
    public static function allChecks(): array
    {
        return [...self::CHECKS, ...self::FOCUS_CHECKS, ...self::RAMP_CHECKS, ...self::SIDEBAR_CHECKS];
    }

    /**
     * How far the accent's hue is from each status color's, in degrees (0 to 180,
     * the short way round the color wheel): status => degrees. Null for every
     * status when the accent has no hue (a black or grey accent cannot be read as
     * a red, an amber or a green), and for a status color that has none.
     *
     * @param  array<string, string>  $tokens  must hold accent, danger, warning and success
     * @return array<string, float|null>
     *
     * @throws InvalidArgumentException when one of them is missing or is not a hex color
     */
    public static function hueGaps(array $tokens): array
    {
        $oklch = [];

        foreach (['accent', ...self::STATUS_COLORS] as $name) {
            $value = self::resolve($tokens, $name);

            if ($value === null) {
                throw new InvalidArgumentException("Token \"{$name}\" is missing or is not a hex color.");
            }

            $oklch[$name] = Color::fromHex($value)->toOklch();
        }

        $gaps = [];

        foreach (self::STATUS_COLORS as $status) {
            if ($oklch['accent'][1] < self::NO_HUE_BELOW || $oklch[$status][1] < self::NO_HUE_BELOW) {
                $gaps[$status] = null;

                continue;
            }

            $gap = abs($oklch['accent'][2] - $oklch[$status][2]);
            $gaps[$status] = $gap > 180.0 ? 360.0 - $gap : $gap;
        }

        return $gaps;
    }

    /**
     * The status colors the accent is too close to: status => degrees of hue
     * between them, for each gap under MIN_HUE_GAP. Empty when the accent is
     * clearly apart from all three.
     *
     * @param  array<string, string>  $tokens
     * @return array<string, float>
     */
    public static function accentTooClose(array $tokens): array
    {
        return array_filter(self::hueGaps($tokens), static fn (?float $gap): bool => $gap !== null && $gap < self::MIN_HUE_GAP);
    }

    /**
     * The contrast ratio of a text color on a background color.
     */
    public static function ratio(string $foreground, string $background): float
    {
        $one = Color::fromHex($foreground)->luminance();
        $two = Color::fromHex($background)->luminance();

        return (max($one, $two) + 0.05) / (min($one, $two) + 0.05);
    }

    /** Whether the text color reaches the minimum ratio on the background. */
    public static function meets(string $foreground, string $background, float $minimum): bool
    {
        return self::ratio($foreground, $background) >= $minimum;
    }

    /**
     * Run every check against one set of tokens.
     *
     * @param  array<string, string>  $tokens  token name (no dashes) => hex color (or var(--name) of one)
     * @param  list<array{0: string, 1: string, 2: float}>|null  $checks  the pairs; null for the 16 of CHECKS
     * @return list<ContrastResult>
     *
     * @throws InvalidArgumentException when a token the checks need is missing or is not a hex color
     */
    public static function check(array $tokens, ?array $checks = null): array
    {
        $results = [];

        foreach ($checks ?? self::CHECKS as [$foreground, $background, $minimum]) {
            $colors = [];

            foreach ([$foreground, $background] as $name) {
                $value = self::resolve($tokens, $name);

                if ($value === null) {
                    throw new InvalidArgumentException("Token \"{$name}\" is missing or is not a hex color.");
                }

                $colors[$name] = $value;
            }

            $results[] = new ContrastResult(
                $foreground,
                $background,
                $minimum,
                self::ratio($colors[$foreground], $colors[$background]),
            );
        }

        return $results;
    }

    /**
     * Every check in {@see self::allChecks()}.
     *
     * @param  array<string, string>  $tokens
     * @return list<ContrastResult>
     *
     * @throws InvalidArgumentException when a token the checks need is missing or is not a hex color
     */
    public static function checkAll(array $tokens): array
    {
        return self::check($tokens, self::allChecks());
    }

    /**
     * The checks of {@see self::allChecks()} a set of tokens fails.
     *
     * @param  array<string, string>  $tokens
     * @return list<ContrastResult>
     */
    public static function allFailures(array $tokens): array
    {
        return array_values(array_filter(
            self::checkAll($tokens),
            static fn (ContrastResult $result): bool => ! $result->passed(),
        ));
    }

    /**
     * A token's color: its hex value, or the hex value of the token it names as
     * var(--name) (--focus is var(--accent-800)). Null when there is none.
     *
     * @param  array<string, string>  $tokens
     */
    public static function resolve(array $tokens, string $name): ?string
    {
        for ($hops = 0; $hops < 4; $hops++) {
            $value = $tokens[$name] ?? null;

            if (! is_string($value)) {
                return null;
            }

            if (Color::isHex($value)) {
                return $value;
            }

            if (preg_match('/^var\(--([a-z0-9-]+)\)$/', trim($value), $match) !== 1) {
                return null;
            }

            $name = $match[1];
        }

        return null;
    }

    /**
     * The checks a set of tokens fails. An empty list means the set passes.
     *
     * @param  array<string, string>  $tokens
     * @return list<ContrastResult>
     */
    public static function failures(array $tokens): array
    {
        return array_values(array_filter(
            self::check($tokens),
            static fn (ContrastResult $result): bool => ! $result->passed(),
        ));
    }

    /** Whether a set of tokens passes every check. */
    public static function passes(array $tokens): bool
    {
        return self::failures($tokens) === [];
    }

    /**
     * The result with the lowest ratio.
     *
     * @param  list<ContrastResult>  $results
     */
    public static function lowest(array $results): ContrastResult
    {
        $lowest = $results[0];

        foreach ($results as $result) {
            if ($result->ratio < $lowest->ratio) {
                $lowest = $result;
            }
        }

        return $lowest;
    }

    /**
     * The contrast of body text, which is ink on paper (the card background).
     *
     * @param  array<string, string>  $tokens
     */
    public static function bodyText(array $tokens): float
    {
        return self::ratio($tokens['ink'], $tokens['paper']);
    }
}
