<?php

namespace Anvil\Platform;

/**
 * Turns a picture someone chose into the logo that is stored: a PNG no larger
 * than 1024 pixels on its longest side, with nothing else in it.
 *
 * The picture is never kept as it was uploaded. It is checked, decoded and
 * drawn again onto a new image with PHP's gd extension, and that new image is
 * what gets saved. Because only the pixels are copied, anything else the file
 * carried (camera details, a location, a comment, a color profile, extra data
 * hidden after the picture) is gone. What the file really is comes from its
 * contents, never from its name or from the type the browser reported.
 *
 *  - Accepted: PNG, JPEG and WebP, up to 1 MB (MAX_BYTES). Anything else is
 *    refused, including GIF and SVG (which can carry script).
 *  - A small file can still hold a huge picture, so the size in pixels is read
 *    from the file's header and checked before anything is decoded
 *    (MAX_PIXELS), together with the memory PHP has left.
 *  - A picture larger than MAX_SIDE is scaled down to fit; a smaller one is
 *    never scaled up. Transparency is kept.
 *  - A JPEG's rotation flag is not applied, since that flag is one of the
 *    details that are removed.
 *
 * Every refusal is an InvalidLogoException with a message that is safe to show.
 */
final class LogoImage
{
    /** The largest file accepted, in bytes: 1 MB. */
    public const MAX_BYTES = 1048576;

    /** The longest side of the stored logo, in pixels. */
    public const MAX_SIDE = 1024;

    /** The most pixels (width times height) that are decoded: 16 million. */
    public const MAX_PIXELS = 16000000;

    /** The kinds of picture that are accepted, as getimagesize() names them. */
    private const ACCEPTED = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];

    /** The bytes every PNG file starts with. */
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** The PNG chunks that make up the picture itself. */
    private const PICTURE_CHUNKS = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'];

    /** Memory kept free besides the decoded picture: the scaled copy and the encoder. */
    private const MEMORY_MARGIN = 16777216;

    /** Whether this PHP can process pictures at all (it needs the gd extension). */
    public static function isAvailable(): bool
    {
        return extension_loaded('gd')
            && function_exists('imagecreatefromstring')
            && function_exists('imagepng');
    }

    /**
     * The PNG to store for the picture in the file at $path.
     *
     * @throws InvalidLogoException the file cannot be used as a logo
     */
    public static function reencode(string $path): string
    {
        if (! self::isAvailable()) {
            throw new InvalidLogoException('Logos cannot be processed on this server, because PHP has no image support (the gd extension).');
        }

        $size = is_file($path) ? @filesize($path) : false;

        if ($size === false || $size === 0) {
            throw new InvalidLogoException('The file is empty or could not be read. Choose the picture again.');
        }

        if ($size > self::MAX_BYTES) {
            throw new InvalidLogoException('The logo is larger than 1 MB. Choose a smaller picture.');
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new InvalidLogoException('The file is empty or could not be read. Choose the picture again.');
        }

        return self::reencodeBytes($contents);
    }

    /**
     * The PNG to store for a picture that is already in memory: the bytes of an
     * uploaded file (see reencode()), or the logo an export or a backup carries
     * (see Anvil\Platform\Transfer\Importer). Every logo that is stored comes
     * out of this method, wherever it came from.
     *
     * @throws InvalidLogoException the bytes cannot be used as a logo
     */
    public static function reencodeBytes(string $contents): string
    {
        if (! self::isAvailable()) {
            throw new InvalidLogoException('Logos cannot be processed on this server, because PHP has no image support (the gd extension).');
        }

        if ($contents === '') {
            throw new InvalidLogoException('The file is empty or could not be read. Choose the picture again.');
        }

        if (strlen($contents) > self::MAX_BYTES) {
            throw new InvalidLogoException('The logo is larger than 1 MB. Choose a smaller picture.');
        }

        // The type comes from the file's own header, not from its name or the
        // type the browser sent along with it.
        $header = @getimagesizefromstring($contents);

        if ($header === false || ! in_array($header[2], self::ACCEPTED, true) || $header[0] < 1 || $header[1] < 1) {
            throw new InvalidLogoException('The file is not a PNG, JPEG or WebP picture. Choose another file.');
        }

        if ($header[0] * $header[1] > self::MAX_PIXELS || ! self::fitsInMemory($header[0] * $header[1])) {
            throw new InvalidLogoException('The picture has too many pixels (the limit is 16 million). Choose a smaller picture.');
        }

        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            throw new InvalidLogoException('The picture could not be read. It may be damaged. Choose another one.');
        }

        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        $width = imagesx($source);
        $height = imagesy($source);

        $scale = min(1.0, self::MAX_SIDE / max($width, $height));
        $newWidth = min(self::MAX_SIDE, max(1, (int) round($width * $scale)));
        $newHeight = min(self::MAX_SIDE, max(1, (int) round($height * $scale)));

        $target = imagecreatetruecolor($newWidth, $newHeight);

        if ($target === false) {
            throw new InvalidLogoException('The picture could not be processed. Choose a smaller one.');
        }

        // Start from a fully transparent canvas and copy the pixels over it as
        // they are, so transparency survives and nothing is blended with black.
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, (int) imagecolorallocatealpha($target, 0, 0, 0, 127));

        $copied = $scale < 1.0
            ? imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height)
            : imagecopy($target, $source, 0, 0, 0, 0, $width, $height);

        ob_start();
        $encoded = $copied && imagepng($target, null, 9);
        $png = (string) ob_get_clean();

        $clean = $encoded ? self::onlyPictureChunks($png) : null;

        if ($clean === null) {
            throw new InvalidLogoException('The picture could not be processed. Choose another one.');
        }

        return $clean;
    }

    /**
     * The PNG with every chunk dropped except the ones that make up the picture
     * (header, palette, transparency, pixel data and the end marker). gd adds a
     * chunk with the picture's resolution; nothing but the picture is kept.
     * Returns null when the bytes are not a whole PNG.
     */
    private static function onlyPictureChunks(string $png): ?string
    {
        if (! str_starts_with($png, self::PNG_SIGNATURE)) {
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

    /**
     * Whether a picture of this many pixels can be decoded with the memory PHP
     * has left. A picture that does not fit would end the request with a fatal
     * error that cannot be caught, so it is refused here instead.
     */
    private static function fitsInMemory(int $pixels): bool
    {
        $limit = self::memoryLimit();

        if ($limit < 0) {
            return true;
        }

        // Once decoded, a picture takes four bytes a pixel.
        return $pixels * 4 + self::MEMORY_MARGIN <= $limit - memory_get_usage();
    }

    /** PHP's memory limit in bytes, or -1 when there is none. */
    private static function memoryLimit(): int
    {
        $setting = trim((string) ini_get('memory_limit'));

        if ($setting === '' || $setting === '-1') {
            return -1;
        }

        $number = (int) $setting;

        return match (strtolower(substr($setting, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
