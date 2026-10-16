<?php

namespace Anvil\Ui;

use RuntimeException;

/**
 * Reads the palettes out of tokens.css.
 *
 * The stylesheet is the single source of the palette values. The contrast
 * command and the tests read it through this class instead of keeping a second
 * copy of the numbers.
 */
final class TokensCss
{
    /** The shipped stylesheet. */
    public static function path(): string
    {
        return dirname(__DIR__).'/resources/css/tokens.css';
    }

    /**
     * The tokens of every palette, light and dark.
     *
     * Only rules shaped like [data-palette="key"] (light) and
     * [data-palette="key"][data-theme="dark"] (dark) are read. Values are
     * returned as written, without the dashes in the names.
     *
     * @return array<string, array{light: array<string, string>, dark: array<string, string>}>
     */
    public static function palettes(?string $path = null): array
    {
        return self::parse(self::read($path ?? self::path()));
    }

    /**
     * @return array<string, array{light: array<string, string>, dark: array<string, string>}>
     */
    public static function parse(string $css): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);

        $palettes = [];

        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);

        foreach ($blocks as $block) {
            $selector = trim($block[1]);

            if (preg_match('/^\[data-palette="([a-z][a-z0-9-]*)"\](\[data-theme="dark"\])?$/', $selector, $match) !== 1) {
                continue;
            }

            $mode = isset($match[2]) && $match[2] !== '' ? 'dark' : 'light';

            // The tokens (--name) and the color-scheme declaration that goes with them.
            preg_match_all('/(?<![\w-])(?:--([a-z0-9-]+)|(color-scheme))\s*:\s*([^;]+);/', $block[2], $declarations, PREG_SET_ORDER);

            foreach ($declarations as $declaration) {
                $name = $declaration[1] !== '' ? $declaration[1] : $declaration[2];

                $palettes[$match[1]][$mode][$name] = trim($declaration[3]);
            }
        }

        foreach ($palettes as $key => $modes) {
            $palettes[$key] = ['light' => $modes['light'] ?? [], 'dark' => $modes['dark'] ?? []];
        }

        return $palettes;
    }

    private static function read(string $path): string
    {
        $css = is_file($path) ? file_get_contents($path) : false;

        if ($css === false) {
            throw new RuntimeException("Cannot read the tokens stylesheet at {$path}.");
        }

        return $css;
    }
}
