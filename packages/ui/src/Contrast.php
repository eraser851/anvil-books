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
     * @param  array<string, string>  $tokens  token name (no dashes) => hex color
     * @return list<ContrastResult>
     *
     * @throws InvalidArgumentException when a token the checks need is missing or is not a hex color
     */
    public static function check(array $tokens): array
    {
        $results = [];

        foreach (self::CHECKS as [$foreground, $background, $minimum]) {
            foreach ([$foreground, $background] as $name) {
                if (! isset($tokens[$name]) || ! Color::isHex($tokens[$name])) {
                    throw new InvalidArgumentException("Token \"{$name}\" is missing or is not a hex color.");
                }
            }

            $results[] = new ContrastResult(
                $foreground,
                $background,
                $minimum,
                self::ratio($tokens[$foreground], $tokens[$background]),
            );
        }

        return $results;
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
