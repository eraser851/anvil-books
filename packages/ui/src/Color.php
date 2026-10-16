<?php

namespace Anvil\Ui;

use InvalidArgumentException;

/**
 * A color in sRGB, with the conversions the theme code needs.
 *
 * Colors are stored as three whole numbers (0 to 255), so a color is always
 * exactly what its hex string says. Perceptual work (moving lightness while
 * keeping the hue) is done in OKLCH, a color space where lightness, chroma
 * (how colorful) and hue are separate numbers.
 *
 * Everything here is plain arithmetic: the same input always gives the same
 * output.
 */
final class Color
{
    private function __construct(
        public readonly int $red,
        public readonly int $green,
        public readonly int $blue,
    ) {}

    /** Whether the text is a hex color: three or six digits, with or without "#". */
    public static function isHex(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#?(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', trim($value)) === 1;
    }

    /**
     * Normalize a hex color to lowercase "#rrggbb".
     *
     * @throws InvalidArgumentException when the text is not a hex color
     */
    public static function normalize(string $hex): string
    {
        return self::fromHex($hex)->hex();
    }

    /**
     * @throws InvalidArgumentException when the text is not a hex color
     */
    public static function fromHex(string $hex): self
    {
        if (! self::isHex($hex)) {
            throw new InvalidArgumentException('Not a hex color: '.$hex);
        }

        $digits = strtolower(ltrim(trim($hex), '#'));

        if (strlen($digits) === 3) {
            $digits = $digits[0].$digits[0].$digits[1].$digits[1].$digits[2].$digits[2];
        }

        return new self(
            (int) hexdec(substr($digits, 0, 2)),
            (int) hexdec(substr($digits, 2, 2)),
            (int) hexdec(substr($digits, 4, 2)),
        );
    }

    /** The color as lowercase "#rrggbb". */
    public function hex(): string
    {
        return sprintf('#%02x%02x%02x', $this->red, $this->green, $this->blue);
    }

    /** The color as "rgba(r, g, b, a)", as the focus-ring token is written. */
    public function rgba(float $alpha): string
    {
        return sprintf('rgba(%d, %d, %d, %s)', $this->red, $this->green, $this->blue, rtrim(rtrim(number_format($alpha, 3, '.', ''), '0'), '.'));
    }

    /**
     * WCAG relative luminance, from 0 (black) to 1 (white).
     */
    public function luminance(): float
    {
        return 0.2126 * self::linear($this->red / 255)
            + 0.7152 * self::linear($this->green / 255)
            + 0.0722 * self::linear($this->blue / 255);
    }

    /**
     * The color in OKLCH.
     *
     * @return array{0: float, 1: float, 2: float} lightness (0 to 1), chroma (0 to about 0.4), hue (0 to 360)
     */
    public function toOklch(): array
    {
        $r = self::linear($this->red / 255);
        $g = self::linear($this->green / 255);
        $b = self::linear($this->blue / 255);

        $l = self::cubeRoot(0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b);
        $m = self::cubeRoot(0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b);
        $s = self::cubeRoot(0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b);

        $lightness = 0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s;
        $a = 1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s;
        $bb = 0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s;

        $chroma = sqrt($a * $a + $bb * $bb);

        // A color with almost no chroma has no meaningful hue; call it 0 so the
        // result does not depend on rounding noise.
        $hue = $chroma < 0.0005 ? 0.0 : fmod(rad2deg(atan2($bb, $a)) + 360.0, 360.0);

        return [$lightness, $chroma < 0.0005 ? 0.0 : $chroma, $hue];
    }

    /**
     * The color with the given OKLCH values.
     *
     * If the chroma is too high to show on a screen at that lightness and hue,
     * the chroma is lowered until it fits. Lightness and hue are kept.
     */
    public static function fromOklch(float $lightness, float $chroma, float $hue): self
    {
        $lightness = min(1.0, max(0.0, $lightness));
        $chroma = max(0.0, $chroma);

        $rgb = self::oklchToLinear($lightness, $chroma, $hue);

        if (! self::inGamut($rgb)) {
            $low = 0.0;
            $high = $chroma;

            for ($i = 0; $i < 28; $i++) {
                $mid = ($low + $high) / 2;

                if (self::inGamut(self::oklchToLinear($lightness, $mid, $hue))) {
                    $low = $mid;
                } else {
                    $high = $mid;
                }
            }

            $rgb = self::oklchToLinear($lightness, $low, $hue);
        }

        return new self(
            self::channel($rgb[0]),
            self::channel($rgb[1]),
            self::channel($rgb[2]),
        );
    }

    /** The cube root, which PHP does not have built in. Negative numbers keep their sign. */
    private static function cubeRoot(float $value): float
    {
        return $value < 0 ? -((-$value) ** (1 / 3)) : $value ** (1 / 3);
    }

    /** sRGB channel (0 to 1) to linear light. */
    private static function linear(float $value): float
    {
        return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }

    /** Linear light (0 to 1) to an sRGB channel (0 to 255). */
    private static function channel(float $linear): int
    {
        $linear = min(1.0, max(0.0, $linear));
        $value = $linear <= 0.0031308 ? 12.92 * $linear : 1.055 * ($linear ** (1 / 2.4)) - 0.055;

        return (int) round(min(1.0, max(0.0, $value)) * 255);
    }

    /**
     * @return array{0: float, 1: float, 2: float} linear red, green and blue (can be outside 0 to 1)
     */
    private static function oklchToLinear(float $lightness, float $chroma, float $hue): array
    {
        $a = $chroma * cos(deg2rad($hue));
        $b = $chroma * sin(deg2rad($hue));

        $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $rgb
     */
    private static function inGamut(array $rgb): bool
    {
        foreach ($rgb as $channel) {
            if ($channel < -0.0005 || $channel > 1.0005) {
                return false;
            }
        }

        return true;
    }
}
