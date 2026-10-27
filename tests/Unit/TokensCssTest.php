<?php

namespace Tests\Unit;

use Anvil\Ui\Contrast;
use Anvil\Ui\DerivedTheme;
use Anvil\Ui\TokensCss;
use PHPUnit\Framework\TestCase;

class TokensCssTest extends TestCase
{
    private const PALETTES = ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'contrast', 'terminal', 'hearth'];

    /** The presets with one mode only: their light rule repeats the dark one. */
    private const DARK_ONLY = ['terminal', 'hearth'];

    public function test_the_stylesheet_holds_the_eight_themes_high_contrast_and_the_two_presets(): void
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

    public function test_the_sidebar_text_is_never_hard_coded_white(): void
    {
        // Light sidebars (Glacier, Saffron) need dark text, so the text color is a token.
        $palettes = TokensCss::palettes();

        $this->assertSame('#0f2a36', $palettes['glacier']['light']['sidebar-ink']);
        $this->assertSame('#2e2510', $palettes['saffron']['light']['sidebar-ink']);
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
