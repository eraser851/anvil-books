<?php

namespace Anvil\Ui;

use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * The small line icons of the shell and the components: drawn inline as SVG in
 * currentColor, 24 by 24 with a 1.8 stroke, so each takes the colour of the text
 * beside it in every theme. Decorative only: every icon carries aria-hidden and
 * focusable="false", and the words beside it (or a visually hidden label) say
 * what it means. Inline SVG is markup, not a script or a style, so the strict
 * Content Security Policy allows it.
 *
 * The rail's glyphs (home, journal, accounts, contacts, reports, lock and
 * settings; and Anvil Keep's: spending, a card; budget, a circle cut in
 * shares; plan, a line that climbs; taxes, a form), the top line's controls
 * (search, menu, theme, mode, sign-out), and the components' marks (check, cross,
 * alert, info, plus, remove, download).
 */
final class Icon
{
    /** Each icon's inner SVG. */
    private const PATHS = [
        'home' => '<path d="M4 11l8-7 8 7"/><path d="M6 10v10h12V10"/><path d="M10 20v-6h4v6"/>',
        'journal' => '<path d="M6 3.5h11a2 2 0 0 1 2 2v15H8a2 2 0 0 1-2-2z"/><path d="M6 18.5a2 2 0 0 1 2-2h11"/><path d="M10 8h5M10 11.5h5"/>',
        'accounts' => '<path d="M9 6h11M9 12h11M9 18h11"/><path d="M4.5 6h.01M4.5 12h.01M4.5 18h.01"/>',
        'contacts' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c1-4 4-6 7-6s6 2 7 6"/>',
        'reports' => '<path d="M4 20h16"/><path d="M7.5 16.5v-5M12 16.5V6.5M16.5 16.5v-8"/>',
        'spending' => '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M3 10h18"/><path d="M7 15h4"/>',
        'budget' => '<circle cx="12" cy="12" r="8"/><path d="M12 4v8l6 5"/>',
        'plan' => '<path d="M4 19l5-6 4 3 7-9"/><path d="M15 7h5v5"/>',
        'taxes' => '<path d="M7 3h7l4 4v14H7z"/><path d="M14 3v4h4"/><path d="M10 12h5M10 16h5"/>',
        'lock' => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>',
        'design' => '<rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><path d="M16.5 13v7M13 16.5h7"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'theme' => '<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="3.2" fill="currentColor"/>',
        'mode' => '<circle cx="12" cy="12" r="8"/><path d="M12 4a8 8 0 0 1 0 16z" fill="currentColor"/>',
        'sign-out' => '<path d="M14 4h5v16h-5"/><path d="M10 8l-4 4 4 4"/><path d="M6 12h9"/>',
        'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'cross' => '<path d="M6 6l12 12M18 6L6 18"/>',
        'alert' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5v5.5M12 16.4v.1"/>',
        'info' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5M12 8h.01"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'remove' => '<path d="M5 7h14"/><path d="M10 7V5h4v2"/><path d="M7 7l1 13h8l1-13"/>',
        'download' => '<path d="M12 4v11"/><path d="M7.5 10.5L12 15l4.5-4.5"/><path d="M5 19h14"/>',
        'search' => '<circle cx="10.5" cy="10.5" r="6"/><path d="M15 15l5 5"/>',
    ];

    /** @return list<string> the names of every icon */
    public static function names(): array
    {
        return array_keys(self::PATHS);
    }

    /**
     * An icon as inline SVG.
     *
     * @param  string  $class  the class on the svg ("icon" for the shell's 18 px size)
     *
     * @throws InvalidArgumentException there is no icon of that name
     */
    public static function svg(string $name, string $class = 'icon'): HtmlString
    {
        if (! isset(self::PATHS[$name])) {
            throw new InvalidArgumentException("There is no icon named \"{$name}\".");
        }

        return new HtmlString('<svg class="'.e($class).'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.self::PATHS[$name].'</svg>');
    }
}
