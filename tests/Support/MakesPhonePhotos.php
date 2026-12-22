<?php

namespace Tests\Support;

/**
 * What a phone adds to a photo, for tests of the picture cleaner: a rotation
 * flag and the camera's name in an Exif block, and other segments a JPEG may
 * carry besides its picture. The pictures themselves are drawn with gd on the
 * spot (see MakesImages), so no binary file has to be committed.
 */
trait MakesPhonePhotos
{
    /** The colors of quarteredJpeg()'s four quarters, as [red, green, blue]. */
    protected const QUARTERS = [
        'top left' => [220, 20, 20],
        'top right' => [20, 200, 20],
        'bottom left' => [20, 20, 220],
        'bottom right' => [230, 230, 20],
    ];

    /** A JPEG whose four quarters each have a color of their own, so that turning or flipping it shows. */
    protected function quarteredJpeg(int $width = 64, int $height = 32): string
    {
        $image = imagecreatetruecolor($width, $height);
        $halfWidth = intdiv($width, 2);
        $halfHeight = intdiv($height, 2);
        $corners = [
            'top left' => [0, 0],
            'top right' => [$halfWidth, 0],
            'bottom left' => [0, $halfHeight],
            'bottom right' => [$halfWidth, $halfHeight],
        ];

        foreach ($corners as $quarter => [$x, $y]) {
            [$red, $green, $blue] = self::QUARTERS[$quarter];
            imagefilledrectangle($image, $x, $y, $x + $halfWidth - 1, $y + $halfHeight - 1, (int) imagecolorallocate($image, $red, $green, $blue));
        }

        ob_start();
        imagejpeg($image, null, 95);

        return (string) ob_get_clean();
    }

    /**
     * The JPEG with an Exif block as a camera writes one: the camera's name
     * and the rotation flag (1 to 8, or any other number to see it ignored).
     *
     * @param  bool  $bigEndian  the byte order of the block: cameras use either
     */
    protected function withOrientation(string $jpeg, int $orientation, string $camera = 'Anvil Test Camera', bool $bigEndian = false): string
    {
        $short = $bigEndian ? 'n' : 'v';
        $long = $bigEndian ? 'N' : 'V';
        $name = $camera."\0";

        // The block's header (8 bytes), then a directory of two entries (2 + 24 bytes) and the offset of the next (4).
        $tiff = ($bigEndian ? 'MM' : 'II').pack($short, 42).pack($long, 8)
            .pack($short, 2)
            .pack($short, 0x010F).pack($short, 2).pack($long, strlen($name)).pack($long, 38)
            .pack($short, 0x0112).pack($short, 3).pack($long, 1).pack($short, $orientation).pack($short, 0)
            .pack($long, 0)
            .$name;

        return $this->withJpegSegment($jpeg, 0xE1, "Exif\0\0".$tiff);
    }

    /** The JPEG with one more segment right after its first marker: 0xE1 to 0xEF are the application's own, 0xFE is a comment. */
    protected function withJpegSegment(string $jpeg, int $marker, string $data): string
    {
        return substr($jpeg, 0, 2)."\xFF".chr($marker).pack('n', strlen($data) + 2).$data.substr($jpeg, 2);
    }

    /**
     * The markers of a JPEG's segments, in order, up to where the picture's own data starts.
     *
     * @return list<int>
     */
    protected function jpegMarkers(string $jpeg): array
    {
        $markers = [];
        $offset = 2;

        while ($offset + 4 <= strlen($jpeg) && $jpeg[$offset] === "\xFF") {
            $marker = ord($jpeg[$offset + 1]);
            $markers[] = $marker;

            if ($marker === 0xDA) {
                break;
            }

            $offset += 2 + (int) unpack('n', substr($jpeg, $offset + 2, 2))[1];
        }

        return $markers;
    }

    /**
     * Which quarter's color each quarter of the picture now has, read at the
     * middle of each quarter. JPEG shifts colors a little, so the nearest wins.
     *
     * @return array<string, string>
     */
    protected function quartersOf(string $picture): array
    {
        $image = imagecreatefromstring($picture);
        $this->assertNotFalse($image, 'The bytes are not a picture.');

        $width = imagesx($image);
        $height = imagesy($image);
        $middles = [
            'top left' => [intdiv($width, 4), intdiv($height, 4)],
            'top right' => [$width - 1 - intdiv($width, 4), intdiv($height, 4)],
            'bottom left' => [intdiv($width, 4), $height - 1 - intdiv($height, 4)],
            'bottom right' => [$width - 1 - intdiv($width, 4), $height - 1 - intdiv($height, 4)],
        ];
        $found = [];

        foreach ($middles as $quarter => [$x, $y]) {
            $color = imagecolorat($image, $x, $y);
            $pixel = [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF];
            $nearest = null;
            $least = PHP_INT_MAX;

            foreach (self::QUARTERS as $name => $wanted) {
                $distance = abs($pixel[0] - $wanted[0]) + abs($pixel[1] - $wanted[1]) + abs($pixel[2] - $wanted[2]);

                if ($distance < $least) {
                    $least = $distance;
                    $nearest = $name;
                }
            }

            $this->assertLessThan(90, $least, 'The '.$quarter.' quarter has none of the four colors.');
            $found[$quarter] = (string) $nearest;
        }

        return $found;
    }
}
