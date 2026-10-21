<?php

namespace Tests\Support;

/**
 * Pictures for tests, made with gd on the spot so no binary file has to be
 * committed, plus a few ways to make them awkward: extra metadata, a header
 * that claims a huge size, a cut-off file.
 */
trait MakesImages
{
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** A PNG with a few colors, so it is not a trivial file. */
    protected function pngImage(int $width = 64, int $height = 32, bool $transparent = false): string
    {
        $image = $this->drawing($width, $height, $transparent);

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    protected function jpegImage(int $width = 64, int $height = 32): string
    {
        $image = $this->drawing($width, $height, false);

        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    protected function webpImage(int $width = 64, int $height = 32): string
    {
        $image = $this->drawing($width, $height, false);

        ob_start();
        imagewebp($image, null, 90);

        return (string) ob_get_clean();
    }

    protected function gifImage(int $width = 16, int $height = 16): string
    {
        $image = $this->drawing($width, $height, false);

        ob_start();
        imagegif($image);

        return (string) ob_get_clean();
    }

    /** The PNG with a text chunk (a place for notes, authors, locations) after its header. */
    protected function withPngTextChunk(string $png, string $keyword, string $text): string
    {
        // The signature (8 bytes) and the header chunk (4 + 4 + 13 + 4 bytes) come first.
        return substr($png, 0, 33).$this->pngChunk('tEXt', $keyword."\0".$text).substr($png, 33);
    }

    /** The PNG with a header that claims another size, as a "decompression bomb" does. */
    protected function pngClaiming(string $png, int $width, int $height): string
    {
        $header = pack('NN', $width, $height).substr($png, 24, 5);

        return substr($png, 0, 16).$header.pack('N', crc32('IHDR'.$header)).substr($png, 33);
    }

    /** The JPEG with a comment, a place for free text, right after its first marker. */
    protected function withJpegComment(string $jpeg, string $comment): string
    {
        return substr($jpeg, 0, 2)."\xFF\xFE".pack('n', strlen($comment) + 2).$comment.substr($jpeg, 2);
    }

    /** The JPEG with an Exif block, where cameras keep the time, the place and the device. */
    protected function withJpegExif(string $jpeg, string $payload): string
    {
        $block = "Exif\0\0".$payload;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($block) + 2).$block.substr($jpeg, 2);
    }

    /**
     * The kinds of chunk in a PNG, in order.
     *
     * @return list<string>
     */
    protected function pngChunkTypes(string $png): array
    {
        $types = [];
        $offset = 8;

        while ($offset + 8 <= strlen($png)) {
            $length = (int) unpack('N', substr($png, $offset, 4))[1];
            $types[] = substr($png, $offset + 4, 4);
            $offset += 12 + $length;
        }

        return $types;
    }

    /**
     * Width, height and kind of a picture, read from its own header.
     *
     * @return array{width: int, height: int, type: int}
     */
    protected function sizeOf(string $picture): array
    {
        $size = getimagesizefromstring($picture);

        $this->assertIsArray($size, 'The bytes are not a picture.');

        return ['width' => $size[0], 'height' => $size[1], 'type' => $size[2]];
    }

    /** The color of one pixel of a PNG, as [red, green, blue, alpha] (alpha 0 is opaque, 127 is clear). */
    protected function pixelOf(string $png, int $x, int $y): array
    {
        $image = imagecreatefromstring($png);
        $this->assertNotFalse($image);

        $color = imagecolorat($image, $x, $y);

        return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF, ($color >> 24) & 0x7F];
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    private function drawing(int $width, int $height, bool $transparent): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);

        if ($transparent) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        } else {
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 240, 240, 240));
        }

        // A solid block in the top left corner (pixel 0, 0 is inside it) and a second color beside it.
        imagefilledrectangle($image, 0, 0, max(0, intdiv($width, 2) - 1), max(0, intdiv($height, 2) - 1), (int) imagecolorallocate($image, 200, 30, 30));
        imagefilledrectangle($image, intdiv($width, 2), intdiv($height, 2), $width - 1, $height - 1, (int) imagecolorallocate($image, 20, 70, 190));

        return $image;
    }
}
