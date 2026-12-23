<?php

namespace Tests\Unit;

use Anvil\Ui\Color;
use Anvil\Ui\Contrast;
use Anvil\Ui\Ramp;
use Anvil\Ui\ThemeDeriver;
use Anvil\Ui\TokensCss;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The accent ramp (plan R5, BM1, BM3): nine steps of one accent, 100 nearest the
 * page and 900 farthest from it, each held to a job; --focus is --accent-800; the
 * sidebar's accent, warning and danger colors beside it.
 */
class RampTest extends TestCase
{
    public function test_harbor_light_is_the_ramp_the_mockups_were_approved_with(): void
    {
        $harbor = TokensCss::palettes()['harbor'];

        $this->assertSame([
            'accent-100' => '#f2f7ff', 'accent-200' => '#e0ecff', 'accent-300' => '#c0d9ff',
            'accent-400' => '#90bcff', 'accent-500' => '#5b9afc', 'accent-600' => '#397add',
            'accent-700' => '#1d5fbf', 'accent-800' => '#084598', 'accent-900' => '#002e70',
        ], Ramp::steps($harbor['light'], 'light'));

        $extras = Ramp::tokens($harbor['light'], 'light');

        $this->assertSame('var(--accent-800)', $extras['focus']);
        $this->assertSame('#5b9afc', $extras['sidebar-accent']);
        $this->assertSame('#bc8a42', $extras['sidebar-warning']);
        $this->assertSame('#ec696e', $extras['sidebar-danger']);
    }

    public function test_dark_mode_runs_from_the_deepest_shade_to_the_lightest(): void
    {
        $steps = array_values(Ramp::steps(TokensCss::palettes()['harbor']['dark'], 'dark'));
        $lightness = array_map(static fn (string $hex): float => Color::fromHex($hex)->toOklch()[0], $steps);

        $this->assertSame('#0f223a', $steps[0]);
        $this->assertSame('#6aa8f5', $steps[6], 'The accent itself is one of the steps.');

        for ($i = 1; $i < 9; $i++) {
            $this->assertGreaterThan($lightness[$i - 1], $lightness[$i], "Step {$i} is lighter than the one before it.");
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function palettes(): array
    {
        $keys = ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast', 'terminal', 'hearth'];

        return array_combine($keys, array_map(static fn (string $key): array => [$key], $keys));
    }

    #[DataProvider('palettes')]
    public function test_every_shipped_palette_has_its_ramp_in_tokens_css_and_passes_every_pair(string $key): void
    {
        $palette = TokensCss::palettes()[$key];
        $darkOnly = $palette['light']['color-scheme'] === 'dark';

        foreach (['light', 'dark'] as $mode) {
            $tokens = $palette[$mode];

            foreach (Ramp::tokens($tokens, $darkOnly ? 'dark' : $mode) as $name => $value) {
                $this->assertSame($value, $tokens[$name] ?? null, "{$key} {$mode} --{$name} is not what the ramp gives: run php artisan anvil:ramp");
            }

            $this->assertSame([], array_map(static fn ($r): string => $r->label(), Contrast::allFailures($tokens)), "{$key} {$mode}");
        }
    }

    /** Lichen's and Linen's dark cards are lighter than the others', and step 200 stood 1.08:1 from them. */
    #[DataProvider('palettes')]
    public function test_in_dark_mode_the_tint_under_the_pointer_can_be_told_from_the_card(string $key): void
    {
        $tokens = TokensCss::palettes()[$key]['dark'];

        $this->assertTrue(
            Contrast::meets($tokens['accent-200'], $tokens['paper'], Ramp::TINT_ON_CARD),
            "{$key} dark: --accent-200 is ".round(Contrast::ratio($tokens['accent-200'], $tokens['paper']), 3).':1 from the card',
        );
        $this->assertTrue(Contrast::meets($tokens['ink'], $tokens['accent-200'], 4.5), "{$key} dark: body text on --accent-200");
    }

    public function test_the_ramp_in_tokens_css_is_up_to_date(): void
    {
        $this->artisan('anvil:ramp', ['--check' => true])
            ->expectsOutputToContain('PASS')
            ->assertExitCode(0);
    }

    public function test_the_check_fails_when_a_color_above_the_ramp_changes(): void
    {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(TokensCss::path()));
        $path = tempnam(sys_get_temp_dir(), 'anvil-ramp');
        file_put_contents($path, str_replace('--accent: #1d5fbf;', '--accent: #2266cc;', $css));

        try {
            $this->artisan('anvil:ramp', ['--check' => true, '--file' => $path])->assertExitCode(1);
            $this->artisan('anvil:ramp', ['--file' => $path])->assertExitCode(0);
            $this->artisan('anvil:ramp', ['--check' => true, '--file' => $path])->assertExitCode(0);
            $this->assertStringContainsString('--accent-700: #2266cc;', (string) file_get_contents($path));
        } finally {
            @unlink($path);
        }
    }

    public function test_a_custom_theme_gets_its_ramp_from_the_derivation(): void
    {
        $theme = ThemeDeriver::derive('#c2185b', null, 'neutral', 'montserrat', 'soft');

        $this->assertSame('#c2185b', $theme->light['accent-700']);
        $this->assertSame('#630029', $theme->light['accent-900']);
        $this->assertSame('#f75486', $theme->dark['accent-600']);
        $this->assertSame('var(--accent-800)', $theme->dark['focus']);
        $this->assertSame([], $theme->failures());
        $this->assertStringContainsString('--accent-100: #fff3f5;', $theme->css());
        $this->assertStringContainsString('--focus: var(--accent-800);', $theme->css());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function accents(): array
    {
        $accents = ['#000000', '#ffffff', '#ff0000', '#00ff00', '#0000ff', '#ffff00', '#00ffff', '#ff00ff', '#808080', '#fff59d', '#1b1b1b', '#7fffd4', '#ffa500', '#4b0082', '#c0c0c0', '#e9a15c', '#86a6ff', '#5f7fcf', '#d8636f'];

        return array_combine($accents, array_map(static fn (string $hex): array => [$hex], $accents));
    }

    #[DataProvider('accents')]
    public function test_every_custom_accent_gets_a_ramp_that_passes_every_pair(string $accent): void
    {
        foreach (['cool', 'neutral', 'warm'] as $tone) {
            $theme = ThemeDeriver::derive($accent, null, $tone);

            $this->assertFalse($theme->usedFallback, "{$accent} {$tone} fell back to the default colors");
            $this->assertSame([], array_map(static fn ($r): string => $r->label(), $theme->failures()), "{$accent} {$tone}");
        }
    }

    public function test_the_sidebar_status_colors_reach_four_and_a_half_to_one_on_the_sidebar(): void
    {
        $tokens = TokensCss::palettes()['glacier']['light'];

        foreach (['warning', 'danger'] as $key) {
            $this->assertGreaterThanOrEqual(4.5, Contrast::ratio(Ramp::sidebarStatus($tokens, $key), $tokens['sidebar']));
        }
    }
}
