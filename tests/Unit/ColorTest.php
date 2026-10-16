<?php

namespace Tests\Unit;

use Anvil\Ui\Color;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ColorTest extends TestCase
{
    public function test_hex_colors_are_normalized_to_lowercase_six_digits(): void
    {
        $this->assertSame('#1d5fbf', Color::normalize('#1D5FBF'));
        $this->assertSame('#1d5fbf', Color::normalize('1d5fbf'));
        $this->assertSame('#aabbcc', Color::normalize('#abc'));
        $this->assertSame('#000000', Color::normalize(' #000 '));
    }

    #[DataProvider('notHex')]
    public function test_text_that_is_not_a_hex_color_is_refused(mixed $value): void
    {
        $this->assertFalse(Color::isHex($value));
    }

    public function test_normalize_throws_for_text_that_is_not_a_hex_color(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Color::normalize('blue');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function notHex(): array
    {
        return [
            'name' => ['blue'],
            'too short' => ['#12'],
            'four digits' => ['#1234'],
            'five digits' => ['#12345'],
            'seven digits' => ['#1234567'],
            'not hex digits' => ['#gggggg'],
            'empty' => [''],
            'number' => [123456],
            'null' => [null],
            'rgb function' => ['rgb(1, 2, 3)'],
        ];
    }

    public function test_luminance_runs_from_black_to_white(): void
    {
        $this->assertSame(0.0, Color::fromHex('#000000')->luminance());
        $this->assertEqualsWithDelta(1.0, Color::fromHex('#ffffff')->luminance(), 1e-9);
        $this->assertEqualsWithDelta(0.2126, Color::fromHex('#ff0000')->luminance(), 1e-9);
    }

    public function test_rgba_text_is_written_the_way_the_stylesheet_writes_it(): void
    {
        $this->assertSame('rgba(29, 95, 191, 0.35)', Color::fromHex('#1d5fbf')->rgba(0.35));
        $this->assertSame('rgba(0, 0, 0, 1)', Color::fromHex('#000000')->rgba(1.0));
    }

    #[DataProvider('hexColors')]
    public function test_a_color_survives_the_trip_through_oklch(string $hex): void
    {
        [$lightness, $chroma, $hue] = Color::fromHex($hex)->toOklch();

        $this->assertSame($hex, Color::fromOklch($lightness, $chroma, $hue)->hex());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hexColors(): array
    {
        $colors = ['#1d5fbf', '#ffff00', '#ff0000', '#00ff00', '#0000ff', '#000000', '#ffffff', '#808080', '#fff59d', '#0b2a4f'];

        return array_combine($colors, array_map(static fn (string $hex): array => [$hex], $colors));
    }

    public function test_oklch_lightness_orders_colors_the_way_people_see_them(): void
    {
        $black = Color::fromHex('#000000')->toOklch()[0];
        $grey = Color::fromHex('#808080')->toOklch()[0];
        $white = Color::fromHex('#ffffff')->toOklch()[0];

        $this->assertEqualsWithDelta(0.0, $black, 1e-6);
        $this->assertGreaterThan($black, $grey);
        $this->assertLessThan($white, $grey);
        $this->assertEqualsWithDelta(1.0, $white, 1e-3);
    }

    public function test_a_gray_has_no_hue_or_chroma(): void
    {
        [, $chroma, $hue] = Color::fromHex('#808080')->toOklch();

        $this->assertSame(0.0, $chroma);
        $this->assertSame(0.0, $hue);
    }

    public function test_a_chroma_too_high_for_a_screen_is_lowered_and_the_hue_is_kept(): void
    {
        $color = Color::fromOklch(0.5, 0.9, 260.0);
        [, $chroma, $hue] = $color->toOklch();

        $this->assertLessThan(0.9, $chroma);
        $this->assertEqualsWithDelta(260.0, $hue, 6.0);
    }

    public function test_lightness_outside_zero_to_one_is_clamped(): void
    {
        $this->assertSame('#000000', Color::fromOklch(-0.5, 0.1, 120.0)->hex());
        $this->assertSame('#ffffff', Color::fromOklch(1.5, 0.1, 120.0)->hex());
    }
}
