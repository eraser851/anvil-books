<?php

namespace Tests\Unit;

use Anvil\Ui\Color;
use Anvil\Ui\Contrast;
use Anvil\Ui\DerivedTheme;
use Anvil\Ui\ThemeDeriver;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ThemeDeriverTest extends TestCase
{
    /** Sidebar choices the battery crosses with every accent. Null means "none chosen". */
    private const SIDEBARS = [null, '#808080', '#ffffff', '#000000', '#ff0000', '#ffff00', '#3b2219', '#f3e7c4'];

    /**
     * The accents every output is checked for: the awkward ones named in the
     * brief, then 40 pseudo-random colors from a fixed seed, so the same
     * colors are tried on every run and every machine.
     *
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function accents(): array
    {
        $accents = ['#ffff00', '#fff59d', '#ff0000', '#00ff00', '#0000ff', '#000000', '#ffffff', '#808080', '#1d5fbf'];

        $state = 20261016;

        $next = static function () use (&$state): int {
            $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;

            return $state >> 7;
        };

        $randomSidebars = [];

        for ($i = 0; $i < 40; $i++) {
            $accents[] = sprintf('#%06x', $next() & 0xFFFFFF);
            $randomSidebars[] = sprintf('#%06x', $next() & 0xFFFFFF);
        }

        $sets = [];

        foreach ($accents as $index => $accent) {
            $sets["accent {$accent}"] = [$accent, $index >= 9 ? $randomSidebars[$index - 9] : null];
        }

        return $sets;
    }

    #[DataProvider('accents')]
    public function test_every_output_passes_every_check_in_both_modes(string $accent, ?string $randomSidebar): void
    {
        $sidebars = [...self::SIDEBARS, ...($randomSidebar === null ? [] : [$randomSidebar])];

        foreach (ThemeDeriver::TONES as $tone) {
            foreach ($sidebars as $sidebar) {
                $label = "{$accent} {$tone} sidebar ".($sidebar ?? 'none');
                $theme = ThemeDeriver::derive($accent, $sidebar, $tone, 'inter', 'soft');

                $failures = array_map(
                    static fn ($result): string => $result->label().' '.round($result->ratio, 2),
                    [...Contrast::failures($theme->light), ...Contrast::failures($theme->dark)],
                );

                $this->assertSame([], $failures, "{$label} fails contrast");
                $this->assertSame([], $theme->failures(), "{$label} fails contrast");
                $this->assertFalse($theme->usedFallback, "{$label} fell back to the default colors");
                $this->assertSame(DerivedTheme::TOKEN_ORDER, array_keys($theme->light), $label);
                $this->assertSame(DerivedTheme::TOKEN_ORDER, array_keys($theme->dark), $label);
            }
        }
    }

    #[DataProvider('accents')]
    public function test_the_same_input_gives_the_same_output(string $accent, ?string $randomSidebar): void
    {
        foreach (ThemeDeriver::TONES as $tone) {
            $first = ThemeDeriver::derive($accent, $randomSidebar, $tone, 'montserrat', 'round');
            $second = ThemeDeriver::derive($accent, $randomSidebar, $tone, 'montserrat', 'round');

            $this->assertSame($first->toArray(), $second->toArray());
            $this->assertSame($first->css(), $second->css());
        }
    }

    public function test_every_color_token_is_a_six_digit_hex_value(): void
    {
        $theme = ThemeDeriver::derive('#c0392b', '#223344', 'warm');

        foreach (['light', 'dark'] as $mode) {
            foreach ($theme->tokens($mode) as $token => $value) {
                if (in_array($token, ['focus-ring', 'radius', 'radius-md', 'radius-sm', 'font-heading'], true)) {
                    continue;
                }

                if ($token === 'focus') {
                    $this->assertSame('var(--accent-800)', $value, "{$mode} --focus is the ramp's 800");

                    continue;
                }

                $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $value, "{$mode} --{$token}");
            }
        }
    }

    public function test_a_pale_yellow_accent_is_darkened_for_light_mode_and_the_hue_is_kept(): void
    {
        $theme = ThemeDeriver::derive('#fff59d');

        $this->assertNotSame('#fff59d', $theme->light['accent']);
        $this->assertTrue(Contrast::meets($theme->light['accent'], $theme->light['paper'], 4.5));
        $this->assertContains('Accent darkened for light mode so links and buttons stay readable.', $theme->adjustments);

        [$lightnessBefore, , $hueBefore] = Color::fromHex('#fff59d')->toOklch();
        [$lightnessAfter, , $hueAfter] = Color::fromHex($theme->light['accent'])->toOklch();

        $this->assertLessThan($lightnessBefore, $lightnessAfter);
        $this->assertEqualsWithDelta($hueBefore, $hueAfter, 6.0);
    }

    public function test_a_pale_yellow_accent_is_fine_as_it_is_in_dark_mode(): void
    {
        $theme = ThemeDeriver::derive('#fff59d');

        $this->assertSame('#fff59d', $theme->dark['accent']);
        $this->assertNotContains('Accent lightened for dark mode so links and buttons stay readable.', $theme->adjustments);
    }

    public function test_pure_red_keeps_its_hue_in_both_modes(): void
    {
        $theme = ThemeDeriver::derive('#ff0000');

        foreach (['light', 'dark'] as $mode) {
            $hue = Color::fromHex($theme->tokens($mode)['accent'])->toOklch()[2];

            $this->assertEqualsWithDelta(29.2, $hue, 8.0, "{$mode} accent drifted from red");
        }
    }

    public function test_a_dark_accent_is_lightened_for_dark_mode(): void
    {
        $theme = ThemeDeriver::derive('#000000');

        $this->assertSame('#000000', $theme->light['accent']);
        $this->assertNotSame('#000000', $theme->dark['accent']);
        $this->assertContains('Accent lightened for dark mode so links and buttons stay readable.', $theme->adjustments);
    }

    public function test_white_cannot_be_link_text_on_a_white_page_so_it_is_darkened(): void
    {
        $theme = ThemeDeriver::derive('#ffffff');

        $this->assertNotSame('#ffffff', $theme->light['accent']);
        $this->assertTrue(Contrast::meets($theme->light['accent'], $theme->light['paper'], 4.5));
        $this->assertSame('#ffffff', $theme->dark['accent']);
    }

    public function test_an_accent_that_already_passes_is_kept_exactly(): void
    {
        $theme = ThemeDeriver::derive('#1d5fbf', null, 'cool');

        $this->assertSame('#1d5fbf', $theme->light['accent']);
        $this->assertSame('#ffffff', $theme->light['accent-ink']);
        $this->assertSame('rgba(29, 95, 191, 0.35)', $theme->light['focus-ring']);
        $this->assertNotContains('Accent darkened for light mode so links and buttons stay readable.', $theme->adjustments);
    }

    public function test_a_chosen_sidebar_that_works_is_kept_exactly(): void
    {
        $dark = ThemeDeriver::derive('#1d5fbf', '#0b2a4f');
        $light = ThemeDeriver::derive('#855400', '#f3e7c4');

        $this->assertSame('#0b2a4f', $dark->light['sidebar']);
        $this->assertSame([], array_filter($dark->adjustments, static fn (string $note): bool => str_starts_with($note, 'Sidebar')));

        $this->assertSame('#f3e7c4', $light->light['sidebar']);
        // A light sidebar gets dark text.
        $this->assertGreaterThan(7.0, Contrast::ratio($light->light['sidebar-ink'], $light->light['sidebar']));
        $this->assertLessThan(0.1, Color::fromHex($light->light['sidebar-ink'])->luminance());
    }

    public function test_a_mid_gray_sidebar_is_moved_until_its_text_is_readable(): void
    {
        $theme = ThemeDeriver::derive('#1d5fbf', '#808080');

        $this->assertNotSame('#808080', $theme->light['sidebar']);
        $this->assertTrue(Contrast::meets($theme->light['sidebar-ink'], $theme->light['sidebar'], 7.0));

        $notes = array_filter($theme->adjustments, static fn (string $note): bool => str_starts_with($note, 'Sidebar'));

        $this->assertCount(1, $notes);
    }

    public function test_dark_mode_always_has_a_dark_sidebar(): void
    {
        foreach (['#ffffff', '#f3e7c4', '#808080', null] as $sidebar) {
            $theme = ThemeDeriver::derive('#1d5fbf', $sidebar);

            $this->assertLessThan(0.05, Color::fromHex($theme->dark['sidebar'])->luminance(), 'sidebar '.($sidebar ?? 'none'));
            $this->assertGreaterThan(0.7, Color::fromHex($theme->dark['sidebar-ink'])->luminance());
        }
    }

    public function test_without_a_sidebar_color_the_light_sidebar_is_a_dark_shade_of_the_accent(): void
    {
        $theme = ThemeDeriver::derive('#a8402a');

        $this->assertLessThan(0.05, Color::fromHex($theme->light['sidebar'])->luminance());

        $hueAccent = Color::fromHex('#a8402a')->toOklch()[2];
        $hueSidebar = Color::fromHex($theme->light['sidebar'])->toOklch()[2];

        $this->assertEqualsWithDelta($hueAccent, $hueSidebar, 8.0);
    }

    public function test_corners_set_the_three_radius_tokens(): void
    {
        $this->assertSame(['2px', '2px', '2px'], $this->radii(ThemeDeriver::derive('#1d5fbf', null, 'cool', 'inter', 'square')));
        $this->assertSame(['12px', '10px', '6px'], $this->radii(ThemeDeriver::derive('#1d5fbf', null, 'cool', 'inter', 'soft')));
        $this->assertSame(['18px', '14px', '9px'], $this->radii(ThemeDeriver::derive('#1d5fbf', null, 'cool', 'inter', 'round')));
    }

    public function test_the_heading_font_choice_sets_the_font_stack(): void
    {
        $theme = ThemeDeriver::derive('#1d5fbf', null, 'cool', 'source-serif-4');

        $this->assertSame('"Source Serif 4", Georgia, ui-serif, serif', $theme->light['font-heading']);
        $this->assertSame($theme->light['font-heading'], $theme->dark['font-heading']);
        $this->assertStringContainsString('JetBrains Mono', ThemeDeriver::derive('#1d5fbf', null, 'cool', 'jetbrains-mono')->light['font-heading']);
    }

    public function test_the_tone_changes_the_page_colors_but_not_the_accent(): void
    {
        $cool = ThemeDeriver::derive('#1d5fbf', null, 'cool');
        $warm = ThemeDeriver::derive('#1d5fbf', null, 'warm');
        $neutral = ThemeDeriver::derive('#1d5fbf', null, 'neutral');

        $this->assertNotSame($cool->light['surface'], $warm->light['surface']);
        $this->assertNotSame($warm->light['surface'], $neutral->light['surface']);
        $this->assertSame($cool->light['accent'], $warm->light['accent']);

        // A neutral page is a true gray.
        $red = Color::fromHex($neutral->light['surface']);
        $this->assertSame($red->red, $red->green);
        $this->assertSame($red->green, $red->blue);
    }

    public function test_the_stylesheet_has_a_light_rule_and_a_dark_rule_with_every_token(): void
    {
        $css = ThemeDeriver::derive('#1d5fbf')->css();

        $this->assertStringContainsString("[data-palette=\"custom\"] {\n  color-scheme: light;", $css);
        $this->assertStringContainsString("[data-palette=\"custom\"][data-theme=\"dark\"] {\n  color-scheme: dark;", $css);

        foreach (DerivedTheme::TOKEN_ORDER as $token) {
            $this->assertSame(2, substr_count($css, "  --{$token}: "), "--{$token} should appear once per mode");
        }
    }

    public function test_the_stylesheet_has_no_inline_style_tricks(): void
    {
        $css = ThemeDeriver::derive('#1d5fbf', '#223344', 'warm', 'jetbrains-mono', 'square')->css();

        $this->assertStringNotContainsString('@import', $css);
        $this->assertStringNotContainsString('url(', $css);
        $this->assertStringNotContainsString('expression', $css);
    }

    /**
     * @param  array{0: mixed, 1?: mixed, 2?: mixed, 3?: mixed, 4?: mixed}  $arguments
     */
    #[DataProvider('badInput')]
    public function test_bad_input_is_refused(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        ThemeDeriver::derive(...$arguments);
    }

    /**
     * @return array<string, array{0: list<mixed>}>
     */
    public static function badInput(): array
    {
        return [
            'accent is a name' => [['blue']],
            'accent is empty' => [['']],
            'sidebar is a name' => [['#1d5fbf', 'navy']],
            'unknown tone' => [['#1d5fbf', null, 'hot']],
            'unknown heading font' => [['#1d5fbf', null, 'cool', 'comic-sans']],
            'unknown corners' => [['#1d5fbf', null, 'cool', 'inter', 'pointy']],
        ];
    }

    public function test_an_empty_sidebar_means_none(): void
    {
        $this->assertSame(
            ThemeDeriver::derive('#1d5fbf', null)->toArray(),
            ThemeDeriver::derive('#1d5fbf', '')->toArray(),
        );
    }

    public function test_three_digit_and_uppercase_hex_give_the_same_theme(): void
    {
        $this->assertSame(
            ThemeDeriver::derive('#aabbcc', '#112233')->toArray(),
            ThemeDeriver::derive('ABC', '123')->toArray(),
        );
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function radii(DerivedTheme $theme): array
    {
        return [$theme->light['radius'], $theme->light['radius-md'], $theme->light['radius-sm']];
    }
}
