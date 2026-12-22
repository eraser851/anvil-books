<?php

namespace Anvil\Platform\Files;

use GdImage;
use InvalidArgumentException;

/**
 * Draws a picture kept as a document's evidence (a receipt photo, a scan)
 * again before it is stored, as LogoImage does for a logo, so that only its
 * pixels are kept: a phone photo's hidden data (camera details, where it was
 * taken, comments, anything hidden after the picture) is gone. LogoImage
 * can't be used for this: it keeps logos to 1 MB and 1,024 pixels and makes
 * every one a PNG, and a receipt needs its full size in its own kind.
 *
 *  - A JPEG stays a JPEG (quality 90), a PNG a PNG, a WebP a WebP. The size in
 *    pixels is kept; nothing is scaled.
 *  - A JPEG's rotation flag (from a phone held sideways) is applied to the
 *    pixels before it is dropped with the rest, so the picture stays upright.
 *  - What comes out is checked once more: a JPEG keeps only its picture's
 *    segments (no APP1 to APP15, no comments), a PNG only its picture's
 *    chunks. gd writes no metadata into a WebP.
 *  - The size in pixels is read from the header and checked before anything
 *    is decoded, together with the memory PHP has left.
 *
 * Every refusal is a FileRefusedException with a reason name; the application
 * words it. It needs PHP's gd extension; without it (or without a kind in
 * it), every picture of that kind is refused with NO_IMAGE_SUPPORT.
 */
final class CleanImage
{
    /** The most pixels (width times height) that are decoded: 50 million, a 48-megapixel phone photo. */
    public const MAX_PIXELS = 50000000;

    /** The quality a JPEG is written at. */
    public const JPEG_QUALITY = 90;

    /** The quality a WebP is written at. */
    public const WEBP_QUALITY = 90;

    /** The bytes every PNG file starts with. */
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** The PNG chunks that make up the picture itself. */
    private const PICTURE_CHUNKS = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'];

    /** Memory kept free besides the decoded picture: a turned copy and the encoder. */
    private const MEMORY_MARGIN = 33554432;

    /** Whether this PHP can draw pictures at all (it needs the gd extension). */
    public static function isAvailable(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatefromstring');
    }

    /** Whether this PHP's gd can read and write pictures of this kind (a gd may be built without WebP). */
    public static function supports(string $kind): bool
    {
        if (! self::isAvailable() || ! FileKind::isImage($kind)) {
            return false;
        }

        [$bit, $writer] = match ($kind) {
            FileKind::JPEG => [IMG_JPG, 'imagejpeg'],
            FileKind::PNG => [IMG_PNG, 'imagepng'],
            default => [IMG_WEBP, 'imagewebp'],
        };

        return (imagetypes() & $bit) !== 0 && function_exists($writer);
    }

    /**
     * The bytes to store for a picture of this kind.
     *
     * @param  string  $kind  FileKind::JPEG, PNG or WEBP, as FileKind::check() or sniff() read it
     *
     * @throws FileRefusedException NO_IMAGE_SUPPORT, UNREADABLE, TOO_MANY_PIXELS, UNDECODABLE or NOT_PROCESSED
     * @throws InvalidArgumentException the kind is not a picture (a mistake in the caller)
     */
    public static function reencode(string $bytes, string $kind): string
    {
        if (! FileKind::isImage($kind)) {
            throw new InvalidArgumentException('CleanImage draws only JPEG, PNG and WebP pictures.');
        }

        if (! self::supports($kind)) {
            throw new FileRefusedException(FileRefusedException::NO_IMAGE_SUPPORT, ['kind' => $kind]);
        }

        $header = @getimagesizefromstring($bytes);
        $expected = match ($kind) {
            FileKind::JPEG => IMAGETYPE_JPEG,
            FileKind::PNG => IMAGETYPE_PNG,
            default => IMAGETYPE_WEBP,
        };

        if ($header === false || $header[2] !== $expected || $header[0] < 1 || $header[1] < 1) {
            throw new FileRefusedException(FileRefusedException::UNREADABLE, ['kind' => $kind]);
        }

        $pixels = $header[0] * $header[1];

        if ($pixels > self::MAX_PIXELS || ! self::fitsInMemory($pixels)) {
            throw new FileRefusedException(FileRefusedException::TOO_MANY_PIXELS, [
                'kind' => $kind,
                'width' => $header[0],
                'height' => $header[1],
                'max_pixels' => self::MAX_PIXELS,
            ]);
        }

        $image = @imagecreatefromstring($bytes);

        if (! $image instanceof GdImage) {
            throw new FileRefusedException(FileRefusedException::UNDECODABLE, ['kind' => $kind]);
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        if ($kind === FileKind::JPEG) {
            $image = self::upright($image, self::orientation($bytes), $kind);
        }

        $out = match ($kind) {
            FileKind::JPEG => self::onlyJpegPicture(self::encode(fn (): bool => imagejpeg($image, null, self::JPEG_QUALITY))),
            FileKind::PNG => self::onlyPngPicture(self::encode(function () use ($image): bool {
                imagealphablending($image, false);
                imagesavealpha($image, true);

                return imagepng($image, null, 6);
            })),
            default => self::encode(function () use ($image): bool {
                imagealphablending($image, false);
                imagesavealpha($image, true);

                return imagewebp($image, null, self::WEBP_QUALITY);
            }),
        };
        unset($image);

        if ($out === null || $out === '' || FileKind::sniff($out) !== $kind) {
            throw new FileRefusedException(FileRefusedException::NOT_PROCESSED, ['kind' => $kind]);
        }

        return $out;
    }

    /**
     * A JPEG's rotation flag (EXIF Orientation, 1 to 8), or 1 when it has none.
     * Read by hand from the first APP1 "Exif" segment's first directory, since
     * PHP's exif extension is not always there.
     */
    public static function orientation(string $jpeg): int
    {
        $offset = 2;
        $length = strlen($jpeg);

        while ($offset + 4 <= $length && $jpeg[$offset] === "\xFF") {
            $marker = ord($jpeg[$offset + 1]);

            if ($marker === 0xDA || $marker === 0xD9) {
                break;
            }

            $size = (int) unpack('n', substr($jpeg, $offset + 2, 2))[1];

            if ($size < 2) {
                break;
            }

            // The segment is its two length bytes, "Exif\0\0" and the TIFF block.
            if ($marker === 0xE1 && $size > 8 && substr($jpeg, $offset + 4, 6) === "Exif\x00\x00") {
                return self::tiffOrientation(substr($jpeg, $offset + 10, $size - 8));
            }

            $offset += 2 + $size;
        }

        return 1;
    }

    /**
     * The JPEG with only the segments that draw the picture: APP0 (JFIF), the
     * tables and the frame, then the scan to the end. APP1 to APP15 (EXIF, XMP,
     * color profiles) and comments are dropped. Null when it is not a whole JPEG.
     */
    public static function onlyJpegPicture(?string $jpeg): ?string
    {
        if ($jpeg === null || ! str_starts_with($jpeg, "\xFF\xD8")) {
            return null;
        }

        $kept = "\xFF\xD8";
        $offset = 2;
        $length = strlen($jpeg);

        while ($offset + 4 <= $length) {
            if ($jpeg[$offset] !== "\xFF") {
                return null;
            }

            $marker = ord($jpeg[$offset + 1]);

            // A marker may be padded with extra 0xFF bytes.
            if ($marker === 0xFF) {
                $offset++;

                continue;
            }

            $size = (int) unpack('n', substr($jpeg, $offset + 2, 2))[1];

            if ($size < 2 || $offset + 2 + $size > $length) {
                return null;
            }

            if ($marker === 0xDA) {
                return $kept.substr($jpeg, $offset);
            }

            $drop = ($marker >= 0xE1 && $marker <= 0xEF) || $marker === 0xFE;

            if (! $drop) {
                $kept .= substr($jpeg, $offset, 2 + $size);
            }

            $offset += 2 + $size;
        }

        return null;
    }

    /** The PNG with every chunk dropped but the picture's own. Null when it is not a whole PNG. */
    public static function onlyPngPicture(?string $png): ?string
    {
        if ($png === null || ! str_starts_with($png, self::PNG_SIGNATURE)) {
            return null;
        }

        $kept = self::PNG_SIGNATURE;
        $offset = strlen($kept);
        $length = strlen($png);
        $finished = false;

        // A chunk is its length (4 bytes), its kind (4), its data and a checksum (4).
        while (! $finished && $offset + 12 <= $length) {
            $size = (int) unpack('N', substr($png, $offset, 4))[1];
            $kind = substr($png, $offset + 4, 4);
            $end = $offset + 12 + $size;

            if ($end > $length) {
                return null;
            }

            if (in_array($kind, self::PICTURE_CHUNKS, true)) {
                $kept .= substr($png, $offset, $end - $offset);
            }

            $finished = $kind === 'IEND';
            $offset = $end;
        }

        return $finished ? $kept : null;
    }

    /** The orientation tag (0x0112) of a TIFF block's first directory, or 1. */
    private static function tiffOrientation(string $tiff): int
    {
        if (strlen($tiff) < 8) {
            return 1;
        }

        $order = substr($tiff, 0, 2);

        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }

        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';
        $first = (int) unpack($long, substr($tiff, 4, 4))[1];

        if ($first < 8 || $first + 2 > strlen($tiff)) {
            return 1;
        }

        $count = (int) unpack($short, substr($tiff, $first, 2))[1];

        for ($i = 0; $i < $count; $i++) {
            $entry = $first + 2 + $i * 12;

            if ($entry + 12 > strlen($tiff)) {
                break;
            }

            if ((int) unpack($short, substr($tiff, $entry, 2))[1] === 0x0112) {
                $value = (int) unpack($short, substr($tiff, $entry + 8, 2))[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** The picture turned and flipped as its orientation says, so it no longer needs the flag. */
    private static function upright(GdImage $image, int $orientation, string $kind): GdImage
    {
        $turn = static function (GdImage $source, int $degrees) use ($kind): GdImage {
            $turned = imagerotate($source, $degrees, 0);

            if (! $turned instanceof GdImage) {
                throw new FileRefusedException(FileRefusedException::NOT_PROCESSED, ['kind' => $kind]);
            }

            return $turned;
        };

        switch ($orientation) {
            case 2:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $image = $turn($image, 180);
                break;
            case 4:
                imageflip($image, IMG_FLIP_VERTICAL);
                break;
            case 5:
                $image = $turn($image, -90);
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 6:
                $image = $turn($image, -90);
                break;
            case 7:
                $image = $turn($image, 90);
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 8:
                $image = $turn($image, 90);
                break;
        }

        return $image;
    }

    /** What an image function writes to the output, or null when it fails. */
    private static function encode(callable $write): ?string
    {
        ob_start();

        try {
            $ok = $write();
        } finally {
            $bytes = (string) ob_get_clean();
        }

        return $ok ? $bytes : null;
    }

    /**
     * Whether a picture of this many pixels can be decoded with the memory PHP
     * has left. One that does not fit would end the request with a fatal error
     * that cannot be caught, so it is refused here instead.
     */
    private static function fitsInMemory(int $pixels): bool
    {
        $setting = trim((string) ini_get('memory_limit'));

        if ($setting === '' || $setting === '-1') {
            return true;
        }

        $number = (int) $setting;
        $limit = match (strtolower(substr($setting, -1))) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };

        // Decoded, a picture takes about four bytes a pixel; turning it upright makes a copy.
        return $pixels * 8 + self::MEMORY_MARGIN <= $limit - memory_get_usage();
    }
}
