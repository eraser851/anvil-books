<?php

namespace App\Support;

use Anvil\Ui\Icon;
use Illuminate\Support\HtmlString;

/**
 * The icons Books draws that the shared set (Anvil\Ui\Icon) does not have:
 * Sales in the rail (a bill with a torn foot) and Print. Drawn exactly as the
 * shared set draws its own (inline SVG in currentColor, 24 by 24, a 1.8
 * stroke, aria-hidden and not focusable); any other name is the shared set's.
 */
final class BooksIcons
{
    /** Each icon's inner SVG. */
    private const PATHS = [
        'sales' => '<path d="M6.5 3.5h11v17l-2.2-1.5-2.2 1.5-2.2-1.5-2.2 1.5-2.2-1.5z"/><path d="M9.5 8h5M9.5 11.5h5M9.5 15h3"/>',
        'print' => '<path d="M7 9V4h10v5"/><rect x="4" y="9" width="16" height="7" rx="1.5"/><path d="M7 14h10v6H7z"/>',
    ];

    /** @return list<string> the names Books adds */
    public static function names(): array
    {
        return array_keys(self::PATHS);
    }

    public static function svg(string $name, string $class = 'icon'): HtmlString
    {
        if (! isset(self::PATHS[$name])) {
            return Icon::svg($name, $class);
        }

        return new HtmlString('<svg class="'.e($class).'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.self::PATHS[$name].'</svg>');
    }
}
