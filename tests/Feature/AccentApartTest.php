<?php

namespace Tests\Feature;

use Anvil\Ui\Console\ContrastCommand;
use Anvil\Ui\Contrast;
use Anvil\Ui\Palettes;
use Anvil\Ui\TokensCss;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * A theme's accent must be clearly apart from that theme's danger, warning and
 * success colors, so a link or a main button is never read as a warning: at
 * least 30 degrees of hue (in OKLCH) from each. The contrast pairs could not see
 * this (an accent and a status color are never drawn on each other), which is how
 * four themes shipped with an accent beside their red, amber or green. The check
 * is part of "php artisan anvil:contrast", so it runs in CI.
 */
class AccentApartTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /** A copy of the shipped stylesheet with the hand-written colors of one theme and mode changed. */
    private function withColors(string $palette, string $mode, array $colors): string
    {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(TokensCss::path()));
        $selector = '[data-palette="'.$palette.'"]'.($mode === 'dark' ? '[data-theme="dark"]' : '').' {';
        $start = strpos($css, "\n".$selector);
        $this->assertNotFalse($start, $selector);
        $end = strpos($css, "\n}", $start);
        $block = substr($css, $start, $end - $start);

        foreach ($colors as $token => $value) {
            $changed = preg_replace('/(--'.preg_quote($token, '/').':\s*)[^;]+;/', '${1}'.$value.';', $block, 1, $count);
            $this->assertSame(1, $count, "--{$token} in {$selector}");
            $block = $changed;
        }

        $path = tempnam(sys_get_temp_dir(), 'anvil-tokens');
        file_put_contents($path, TokensCss::withRamp(substr($css, 0, $start).$block.substr($css, $end)));

        return $this->files[] = $path;
    }

    /** @return array{0: int, 1: string} the exit code and what the command printed */
    private function contrast(?string $file = null): array
    {
        $buffer = new BufferedOutput;
        $code = $this->app->make(Kernel::class)->call('anvil:contrast', $file === null ? [] : ['--file' => $file], $buffer);

        return [$code, $buffer->fetch()];
    }

    public function test_the_gap_is_the_hue_between_the_accent_and_each_status_color(): void
    {
        // Lagoon as it shipped before: a coral accent beside its own red.
        $before = ['accent' => '#bd3c11', 'danger' => '#a3173a', 'warning' => '#8a5c00', 'success' => '#16775a'];

        $gaps = Contrast::hueGaps($before);

        $this->assertSame(['danger', 'warning', 'success'], array_keys($gaps));
        $this->assertEqualsWithDelta(22.1, $gaps['danger'], 0.1);
        $this->assertEqualsWithDelta(38.5, $gaps['warning'], 0.1);
        $this->assertEqualsWithDelta(130.6, $gaps['success'], 0.1);

        $this->assertSame(['danger'], array_keys(Contrast::accentTooClose($before)));

        // The sea blue that replaced it is far from all three.
        $this->assertSame([], Contrast::accentTooClose([...$before, 'accent' => '#166ab1']));
        $this->assertGreaterThan(80.0, min(Contrast::hueGaps([...$before, 'accent' => '#166ab1'])));
    }

    public function test_the_gap_goes_the_short_way_round_the_color_wheel(): void
    {
        // A red at about 20 degrees and a magenta at about 350: 30 apart, not 330.
        $gaps = Contrast::hueGaps(['accent' => '#c8324b', 'danger' => '#c83296', 'warning' => '#8a5c00', 'success' => '#16775a']);

        $this->assertLessThan(60.0, $gaps['danger']);
    }

    public function test_an_accent_with_no_hue_cannot_be_mistaken_for_a_status_color(): void
    {
        // Volt's light accent: black, with lime words on it.
        $tokens = ['accent' => '#1c1c1c', 'danger' => '#b3261e', 'warning' => '#7a5a00', 'success' => '#1c6b2a'];

        $this->assertSame(['danger' => null, 'warning' => null, 'success' => null], Contrast::hueGaps($tokens));
        $this->assertSame([], Contrast::accentTooClose($tokens));
    }

    public function test_every_shipped_theme_keeps_its_accent_apart_or_is_on_the_short_list_with_a_reason(): void
    {
        $palettes = TokensCss::palettes();
        $allowed = ContrastCommand::ACCENT_ALLOWED;
        $needed = [];

        foreach (Palettes::shipped() as $key) {
            foreach (['light', 'dark'] as $mode) {
                foreach (Contrast::accentTooClose($palettes[$key][$mode]) as $status => $gap) {
                    $needed[] = "{$key} {$mode} {$status}";
                    $this->assertArrayHasKey("{$key} {$mode} {$status}", $allowed, sprintf('%s %s: the accent is %.0f degrees of hue from %s', $key, $mode, $gap, $status));
                }
            }
        }

        // Nothing is on the list that does not need to be: an exception does not outlive its reason.
        sort($needed);
        $listed = array_keys($allowed);
        sort($listed);
        $this->assertSame($needed, $listed);

        foreach ($allowed as $reason) {
            $this->assertGreaterThan(40, strlen($reason), 'an exception needs its reason');
        }

        // The four themes of the theme sheet and Fern are not on it, in the modes that were changed.
        foreach (['lagoon light', 'lagoon dark', 'saffron light', 'saffron dark', 'clay light', 'clay dark', 'volt light', 'fern light', 'fern dark'] as $changed) {
            foreach (Contrast::STATUS_COLORS as $status) {
                $this->assertArrayNotHasKey("{$changed} {$status}", $allowed);
            }
        }
    }

    public function test_the_command_passes_on_the_shipped_stylesheet_and_lists_what_it_allows(): void
    {
        [$code, $output] = $this->contrast();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Accents: every accent is at least 30 degrees of hue from its theme\'s danger, warning and success colors', $output);

        foreach (array_keys(ContrastCommand::ACCENT_ALLOWED) as $key) {
            [$palette, $mode, $status] = explode(' ', $key);
            $this->assertMatchesRegularExpression('/NOTE: '.preg_quote(Palettes::label($palette), '/').' '.$mode.': the accent is \d+ degrees of hue from '.$status.'; allowed: /', $output);
        }
    }

    public function test_the_accent_column_says_how_far_the_nearest_status_color_is(): void
    {
        [, $output] = $this->contrast();

        $this->assertStringContainsString('Accent apart', $output);
        $this->assertMatchesRegularExpression('/\|\s*Lagoon\s*\|\s*light\s*\|.*\|\s*83° \(success\)\s*\|/', $output);
        $this->assertMatchesRegularExpression('/\|\s*Volt\s*\|\s*light\s*\|.*\|\s*no hue\s*\|/', $output);

        // The four themes of December 2026: Claret's danger is an orange-red, clear of its burgundy, and Pewter's grey has no hue.
        foreach ([
            'Claret' => ['33° (danger)', '38° (danger)'],
            'Pewter' => ['no hue', 'no hue'],
            'Lichen' => ['43° (success)', '37° (warning)'],
            'Linen' => ['85° (success)', '87° (success)'],
        ] as $name => [$light, $dark]) {
            $this->assertMatchesRegularExpression('/\|\s*'.$name.'\s*\|\s*light\s*\|.*\|\s*'.preg_quote($light, '/').'\s*\|/', $output, "{$name} light");
            $this->assertMatchesRegularExpression('/\|\s*'.$name.'\s*\|\s*dark\s*\|.*\|\s*'.preg_quote($dark, '/').'\s*\|/', $output, "{$name} dark");
        }
    }

    /** @return array<string, array{string, string, array<string, string>, string}> */
    public static function accentsAsTheyShipped(): array
    {
        return [
            'Lagoon light, coral beside its red' => ['lagoon', 'light', ['accent' => '#bd3c11', 'accent-soft' => '#fde8df'], 'Lagoon light: the accent (#bd3c11) is 22 degrees of hue from danger (#a3173a); it needs 30 or more.'],
            'Lagoon dark' => ['lagoon', 'dark', ['accent' => '#ff8a65', 'accent-ink' => '#2a0c02', 'accent-soft' => '#3a1d14'], 'Lagoon dark: the accent (#ff8a65) is 29 degrees of hue from danger'],
            'Saffron light, gold beside its amber' => ['saffron', 'light', ['accent' => '#855400', 'accent-soft' => '#fbefc9'], 'Saffron light: the accent (#855400) is 18 degrees of hue from warning'],
            'Saffron dark' => ['saffron', 'dark', ['accent' => '#f2c14e', 'accent-ink' => '#231a03', 'accent-soft' => '#352a0e'], 'Saffron dark: the accent (#f2c14e) is 25 degrees of hue from warning'],
            'Clay light, terracotta beside its red' => ['clay', 'light', ['accent' => '#a8402a', 'accent-soft' => '#f8e3d9'], 'Clay light: the accent (#a8402a) is 19 degrees of hue from danger'],
            'Clay dark' => ['clay', 'dark', ['accent' => '#f08a68', 'accent-ink' => '#2a120a', 'accent-soft' => '#3a2219'], 'Clay dark: the accent (#f08a68) is 28 degrees of hue from danger'],
            'Volt light, green beside its green' => ['volt', 'light', ['accent' => '#3d6a00', 'accent-ink' => '#f7ffe6'], 'Volt light: the accent (#3d6a00) is 18 degrees of hue from success'],
            'Fern light, forest green beside its green' => ['fern', 'light', ['accent' => '#2b6644', 'accent-soft' => '#e6efe3'], 'Fern light: the accent (#2b6644) is 1 degrees of hue from success (#1f7a4d)'],
            'Fern dark' => ['fern', 'dark', ['accent' => '#8fd19e', 'accent-ink' => '#0f1a12', 'accent-soft' => '#1f3122'], 'Fern dark: the accent (#8fd19e) is 5 degrees of hue from success'],
        ];
    }

    #[DataProvider('accentsAsTheyShipped')]
    public function test_the_accents_the_four_themes_shipped_with_would_fail_now(string $palette, string $mode, array $colors, string $message): void
    {
        [$code, $output] = $this->contrast($this->withColors($palette, $mode, $colors));

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString($message, preg_replace('/\s+/', ' ', $output));
        $this->assertStringContainsString('FAIL', $output);
    }

    public function test_an_exception_that_is_no_longer_needed_fails_so_the_list_stays_true(): void
    {
        // Volt dark with a violet accent: clear of green, so its exception has no reason left.
        [$code, $output] = $this->contrast($this->withColors('volt', 'dark', ['accent' => '#b7a1ff', 'accent-ink' => '#14092e', 'accent-soft' => '#231a3d']));

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('Volt dark: the accent is allowed to be near success, but it no longer is', preg_replace('/\s+/', ' ', $output));
    }
}
