<?php

namespace Tests\Unit;

use Anvil\Ui\AccentCheck;
use Anvil\Ui\Color;
use Anvil\Ui\Contrast;
use Anvil\Ui\ThemeDeriver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which colors can be the install's accent: the ones the Custom theme can use
 * as they are in light mode, by the same contrast rules.
 */
class AccentCheckTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function readableAccents(): array
    {
        return [
            'the default blue' => ['#1d5fbf'],
            'a strong red' => ['#c0392b'],
            'a green' => ['#2b6644'],
            'a purple' => ['#7a39b2'],
            'pure blue' => ['#0000ff'],
            'black' => ['#000000'],
            'capital letters' => ['#C0392B'],
            'without a hash' => ['1d5fbf'],
            'three digits' => ['#036'],
        ];
    }

    #[DataProvider('readableAccents')]
    public function test_a_color_that_reads_well_on_a_light_page_is_accepted(string $accent): void
    {
        $this->assertNull(AccentCheck::problem($accent));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function tooLightAccents(): array
    {
        return [
            'pale yellow' => ['#fff59d'],
            'white' => ['#ffffff'],
            'a light grey' => ['#bbbbbb'],
            'a light grey in three digits' => ['#abc'],
            'plain red' => ['#ff0000'],
            'a bright sky blue' => ['#3498db'],
            'a bright orange' => ['#e67e22'],
            'bright green' => ['#00ff00'],
        ];
    }

    #[DataProvider('tooLightAccents')]
    public function test_a_color_that_is_too_light_to_read_as_links_and_buttons_is_refused(string $accent): void
    {
        $problem = AccentCheck::problem($accent);

        $this->assertNotNull($problem);
        $this->assertStringContainsString('does not have enough contrast', $problem);
    }

    #[DataProvider('tooLightAccents')]
    public function test_the_message_names_a_color_that_works(string $accent): void
    {
        $problem = (string) AccentCheck::problem($accent);

        preg_match('/closest color that does is (#[0-9a-f]{6})\./', $problem, $match);

        $this->assertNotEmpty($match, 'the message names a color');

        // The color it names is accepted, and it is the one the Custom theme would use in light mode.
        $this->assertNull(AccentCheck::problem($match[1]));
        $this->assertSame(ThemeDeriver::derive($accent)->light['accent'], $match[1]);
    }

    public function test_what_is_accepted_passes_every_contrast_check_in_both_modes_unchanged_in_light_mode(): void
    {
        foreach (array_merge(...array_values(self::readableAccents())) as $accent) {
            $theme = ThemeDeriver::derive($accent);

            $this->assertSame(Color::normalize($accent), $theme->light['accent'], $accent);
            $this->assertSame([], Contrast::failures($theme->light), $accent);
            $this->assertSame([], Contrast::failures($theme->dark), $accent);
        }
    }

    public function test_needing_a_lighter_color_in_dark_mode_does_not_count_against_a_color(): void
    {
        // The default accent is moved in dark mode, as nearly every brand color is.
        $theme = ThemeDeriver::derive('#1d5fbf');

        $this->assertNotSame('#1d5fbf', $theme->dark['accent']);
        $this->assertNull(AccentCheck::problem('#1d5fbf'));
    }

    public function test_something_that_is_not_a_hex_color_is_refused(): void
    {
        foreach (['red', '#12', '#1234567', '#gggggg', '', 'rgb(0,0,0)', '#fff;}body{display:none'] as $notHex) {
            $this->assertSame('The accent color must be a hex value like #1d5fbf.', AccentCheck::problem($notHex), $notHex);
        }
    }

    public function test_the_message_is_plain_language_without_the_raw_input(): void
    {
        $problem = (string) AccentCheck::problem('#fff59d');

        $this->assertStringNotContainsString('fff59d', $problem);
        $this->assertStringContainsString('light page', $problem);
    }
}
