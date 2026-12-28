<?php

namespace App\Support;

use Anvil\Ui\Icon;
use Illuminate\Support\HtmlString;

/**
 * The icons Books draws that the shared set (Anvil\Ui\Icon) does not have:
 * Sales in the rail (a bill with a torn foot), Expenses in the rail (a card
 * with money leaving it), Bank in the rail (a gable on three pillars),
 * Recurring in the rail (two arrows going round), Print, and the paperclip of a receipt. Drawn exactly as the
 * shared set draws its own (inline SVG in currentColor, 24 by 24, a 1.8
 * stroke, aria-hidden and not focusable); any other name is the shared set's.
 */
final class BooksIcons
{
    /** Each icon's inner SVG. */
    private const PATHS = [
        'sales' => '<path d="M6.5 3.5h11v17l-2.2-1.5-2.2 1.5-2.2-1.5-2.2 1.5-2.2-1.5z"/><path d="M9.5 8h5M9.5 11.5h5M9.5 15h3"/>',
        'expenses' => '<rect x="3" y="6" width="12.5" height="12" rx="2"/><path d="M3 10h12.5"/><path d="M6 14.5h3"/><path d="M17.5 12h4"/><path d="M19.5 9.5 22 12l-2.5 2.5"/>',
        'bank' => '<path d="M4 9.5 12 4.5l8 5"/><path d="M4.5 9.5h15"/><path d="M7 12.5v5M12 12.5v5M17 12.5v5"/><path d="M4 20h16"/>',
        'recurring' => '<path d="M4.5 11.5a7.6 7.6 0 0 1 13-4.8L19.5 9"/><path d="M19.5 4.5V9H15"/><path d="M19.5 12.5a7.6 7.6 0 0 1-13 4.8L4.5 15"/><path d="M4.5 19.5V15H9"/>',
        'clip' => '<path d="M8.5 12.5l5.8-5.8a2.6 2.6 0 0 1 3.7 3.7l-7.4 7.4a4.2 4.2 0 0 1-5.9-5.9L12 4.6"/>',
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
