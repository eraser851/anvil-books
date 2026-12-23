<?php

namespace Tests\Unit;

use Anvil\Ui\Contrast;
use Anvil\Ui\DerivedTheme;
use Anvil\Ui\TokensCss;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TokensCssTest extends TestCase
{
    private const PALETTES = ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast', 'terminal', 'hearth'];

    /** The presets with one mode only: their light rule repeats the dark one. */
    private const DARK_ONLY = ['terminal', 'hearth'];

    public function test_the_stylesheet_holds_the_twelve_themes_high_contrast_and_the_two_presets(): void
    {
        $this->assertSame(self::PALETTES, array_keys(TokensCss::palettes()));
    }

    public function test_every_palette_defines_every_token_in_both_modes(): void
    {
        foreach (TokensCss::palettes() as $key => $modes) {
            foreach (['light', 'dark'] as $mode) {
                $tokens = $modes[$mode];

                foreach (DerivedTheme::TOKEN_ORDER as $token) {
                    $this->assertArrayHasKey($token, $tokens, "{$key} {$mode} is missing --{$token}");
                }

                $this->assertSame(in_array($key, self::DARK_ONLY, true) ? 'dark' : $mode, $tokens['color-scheme'], "{$key} {$mode} has the wrong color-scheme");
            }

            if (in_array($key, self::DARK_ONLY, true)) {
                $this->assertSame($modes['dark'], $modes['light'], "{$key} is dark only, so its light rule repeats the dark one");
            }
        }
    }

    public function test_every_palette_passes_every_contrast_check_in_both_modes(): void
    {
        foreach (TokensCss::palettes() as $key => $modes) {
            foreach (['light', 'dark'] as $mode) {
                $failures = array_map(
                    static fn ($result): string => $result->label(),
                    Contrast::failures($modes[$mode]),
                );

                $this->assertSame([], $failures, "{$key} {$mode} fails contrast");
            }
        }
    }

    public function test_harbor_is_exactly_as_specified(): void
    {
        $harbor = TokensCss::palettes()['harbor'];

        $this->assertSame('#1d5fbf', $harbor['light']['accent']);
        $this->assertSame('#0b2a4f', $harbor['light']['sidebar']);
        $this->assertSame('rgba(29, 95, 191, 0.35)', $harbor['light']['focus-ring']);
        $this->assertSame('12px', $harbor['light']['radius']);
        $this->assertSame('#6aa8f5', $harbor['dark']['accent']);
        $this->assertSame('#07101d', $harbor['dark']['sidebar']);
    }

    /**
     * The colors each of the four themes of December 2026 was approved with: its page, soft tone,
     * accent and ink, and where they are used in dark mode (the ink is the card).
     *
     * @return array<string, array{0: string, 1: array<string, string>, 2: array<string, string>}>
     */
    public static function approvedColors(): array
    {
        return [
            'claret' => ['claret', ['surface' => '#f6ecee', 'sidebar-muted' => '#d5a7b1', 'accent' => '#7e3546', 'ink' => '#2a0e16', 'sidebar' => '#2a0e16', 'radius' => '8px'], ['paper' => '#2a0e16', 'accent' => '#d5a7b1', 'sidebar-active' => '#7e3546', 'ink' => '#f6ecee']],
            'pewter' => ['pewter', ['surface' => '#f5f5f3', 'sidebar-muted' => '#c4c5c1', 'accent' => '#5a5c60', 'ink' => '#131416', 'sidebar' => '#131416', 'radius' => '4px'], ['paper' => '#131416', 'accent' => '#c4c5c1', 'sidebar-active' => '#5a5c60', 'ink' => '#f5f5f3']],
            'lichen' => ['lichen', ['surface' => '#f5f3e8', 'sidebar-active' => '#c9cfaf', 'accent' => '#68734a', 'ink' => '#252a18', 'sidebar' => '#e6e8d3', 'radius' => '14px'], ['paper' => '#252a18', 'accent' => '#c9cfaf', 'ink' => '#f5f3e8']],
            'linen' => ['linen', ['surface' => '#f6f1e9', 'sidebar-active' => '#dfd1bf', 'accent' => '#345c7d', 'ink' => '#2f2721', 'sidebar' => '#ece2d3', 'radius' => '10px'], ['paper' => '#2f2721', 'accent' => '#9dbdda', 'sidebar-muted' => '#9d8c7a', 'ink' => '#f6f1e9']],
        ];
    }

    /**
     * @param  array<string, string>  $light
     * @param  array<string, string>  $dark
     */
    #[DataProvider('approvedColors')]
    public function test_the_four_themes_of_december_2026_keep_the_colors_they_were_approved_with(string $key, array $light, array $dark): void
    {
        $palette = TokensCss::palettes()[$key];

        foreach (['light' => $light, 'dark' => $dark] as $mode => $colors) {
            foreach ($colors as $token => $value) {
                $this->assertSame($value, $palette[$mode][$token], "{$key} {$mode} --{$token}");
            }
        }
    }

    public function test_the_sidebar_text_is_never_hard_coded_white(): void
    {
        // Light sidebars (Glacier, Saffron, Lichen, Linen) need dark text, so the text color is a token.
        $palettes = TokensCss::palettes();

        $this->assertSame('#0f2a36', $palettes['glacier']['light']['sidebar-ink']);
        $this->assertSame('#2e2510', $palettes['saffron']['light']['sidebar-ink']);
        $this->assertSame('#252a18', $palettes['lichen']['light']['sidebar-ink']);
        $this->assertSame('#2f2721', $palettes['linen']['light']['sidebar-ink']);
    }

    public function test_the_parser_reads_only_palette_rules_and_ignores_comments(): void
    {
        $css = <<<'CSS'
        /* [data-palette="ghost"] { --ink: #000000; } */
        :root { --font-body: Inter; }
        [data-palette="one"] { --ink: #111111; }
        [data-palette="one"][data-theme="dark"] { --ink: #eeeeee; }
        .something { --ink: #123456; }
        CSS;

        $this->assertSame(
            ['one' => ['light' => ['ink' => '#111111'], 'dark' => ['ink' => '#eeeeee']]],
            TokensCss::parse($css),
        );
    }
}
