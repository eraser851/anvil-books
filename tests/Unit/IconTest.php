<?php

namespace Tests\Unit;

use Anvil\Ui\Icon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The shared line icons: every one is well-formed, drawn the same way, and silent to
 * a screen reader. The names below are what the two products' screens ask for, so a
 * name that goes missing is found here and not on a page.
 */
class IconTest extends TestCase
{
    public function test_the_set_has_the_names_both_products_use(): void
    {
        $this->assertSame([
            'home', 'journal', 'accounts', 'contacts', 'reports', 'spending', 'budget', 'plan', 'taxes', 'lock', 'settings', 'design',
            'menu', 'theme', 'mode', 'sign-out', 'check', 'cross', 'alert', 'info', 'plus', 'remove', 'download', 'search',
        ], Icon::names());
    }

    public function test_every_icon_is_well_formed_and_drawn_in_the_set_s_style(): void
    {
        $drawings = [];

        foreach (Icon::names() as $name) {
            $svg = simplexml_load_string((string) Icon::svg($name, 'icon'));

            $this->assertNotFalse($svg, $name);
            $this->assertSame(
                ['icon', '0 0 24 24', 'none', 'currentColor', '1.8', 'round', 'round', 'true', 'false'],
                array_map(static fn (string $key): string => (string) $svg[$key], ['class', 'viewBox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'aria-hidden', 'focusable']),
                $name,
            );

            foreach ($svg->children() as $shape) {
                $this->assertContains($shape->getName(), ['path', 'circle', 'rect'], $name);
                $this->assertNull($shape['stroke'], "{$name}: every line takes the text's color");
                $this->assertNull($shape['style'], "{$name}: the Content Security Policy refuses a style");
            }

            $drawings[$name] = (string) $svg->asXML();
        }

        $this->assertSame($drawings, array_unique($drawings), 'no two icons are the same drawing');
    }

    public function test_an_unknown_name_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Icon::svg('no-such-icon');
    }
}
