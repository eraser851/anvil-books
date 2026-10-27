<?php

namespace Anvil\Ui;

use Illuminate\Support\HtmlString;

/**
 * The product's engraved illustrations (empty states and error pages), inline in
 * the page so they take the theme's quiet ink through currentColor: the strict
 * Content Security Policy allows no inline style, and an <img> could not take
 * the color. Each is a file resources/illustrations/<name>.svg of the application;
 * a product without that file shows nothing.
 *
 * A file is used only when it is a small SVG with no script, style or event
 * attribute in it (the drawings are plain paths in currentColor). The class
 * "illustration" is added to its root, which components.css sizes and colors.
 */
final class Illustration
{
    /** Bigger than any drawing of the set (they are 1 to 3 KB). */
    private const MAX_BYTES = 16384;

    public static function inline(string $name): HtmlString
    {
        if (preg_match('/^[a-z0-9-]{1,40}$/D', $name) !== 1) {
            return new HtmlString('');
        }

        $path = resource_path('illustrations'.DIRECTORY_SEPARATOR.$name.'.svg');

        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return new HtmlString('');
        }

        $svg = trim((string) file_get_contents($path));

        if (! str_starts_with($svg, '<svg ') || preg_match('/<(script|style|foreignObject)\b|\s(on[a-z]+|style)\s*=|javascript:/i', $svg) === 1) {
            return new HtmlString('');
        }

        return new HtmlString('<svg class="illustration" '.substr($svg, 5));
    }
}
