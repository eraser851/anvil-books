<?php

namespace Anvil\Platform\Files;

use InvalidArgumentException;

/**
 * The four kinds of file an application keeps as a document's evidence (a
 * receipt, a statement, a warranty): PDF, JPEG, PNG and WebP. What a file is
 * comes from its first bytes, never from its name or the type the browser sent
 * with it; the name's extension only has to agree with what the bytes are.
 *
 * Refusals are FileRefusedException with a reason name; the application words
 * them. Limits on size and on how many files a document holds are the
 * application's too.
 */
final class FileKind
{
    public const PDF = 'application/pdf';

    public const JPEG = 'image/jpeg';

    public const PNG = 'image/png';

    public const WEBP = 'image/webp';

    /** Every kind taken, in the order pages name them. */
    public const ALL = [self::PDF, self::JPEG, self::PNG, self::WEBP];

    /** The kinds that are pictures, which CleanImage draws again. */
    public const IMAGES = [self::JPEG, self::PNG, self::WEBP];

    /**
     * What lookalike() can name, for an application to word each one
     * ("a ZIP archive"). Bytes that are none of these are named null.
     */
    public const LOOKALIKES = [
        'word_document',
        'excel_workbook',
        'powerpoint_presentation',
        'zip_archive',
        'gif_picture',
        'bmp_picture',
        'tiff_picture',
        'heic_picture',
        'avif_picture',
        'video',
        'program',
        'old_office_document',
        'gzip_file',
        'rar_archive',
        '7zip_archive',
        'svg_drawing',
        'web_page',
        'plain_text',
    ];

    /** File name extensions, by the kind they say a file is. */
    private const EXTENSIONS = [
        'pdf' => self::PDF,
        'jpg' => self::JPEG,
        'jpeg' => self::JPEG,
        'jpe' => self::JPEG,
        'jfif' => self::JPEG,
        'png' => self::PNG,
        'webp' => self::WEBP,
    ];

    /**
     * The kind of file the bytes are, checked against its name.
     *
     * A name with no extension at all is taken: the application can give it
     * one (extension()). A name whose extension is another kind, or none of
     * the four, is refused, as are bytes of no known kind.
     *
     * @param  string  $name  the name the file came with, only for its extension
     * @return string one of ALL
     *
     * @throws FileRefusedException EMPTY, UNKNOWN_KIND, NAME_UNKNOWN_KIND or NAME_DISAGREES
     */
    public static function check(string $bytes, string $name): string
    {
        if ($bytes === '') {
            throw new FileRefusedException(FileRefusedException::EMPTY);
        }

        $kind = self::sniff($bytes);
        $named = self::fromName($name);

        if ($kind === null) {
            throw new FileRefusedException(FileRefusedException::UNKNOWN_KIND, ['named' => $named, 'looks_like' => self::lookalike($bytes)]);
        }

        if ($named === null && self::hasExtension($name)) {
            throw new FileRefusedException(FileRefusedException::NAME_UNKNOWN_KIND, ['kind' => $kind]);
        }

        if ($named !== null && $named !== $kind) {
            throw new FileRefusedException(FileRefusedException::NAME_DISAGREES, ['kind' => $kind, 'named' => $named]);
        }

        return $kind;
    }

    /** The kind the bytes are, or null when they are none of the four. */
    public static function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, '%PDF-') => self::PDF,
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::JPEG,
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::PNG,
            strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => self::WEBP,
            default => null,
        };
    }

    /** The kind a file's name says it is, or null when its extension is none of the four (or it has none). */
    public static function fromName(string $name): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return self::EXTENSIONS[$extension] ?? null;
    }

    /** Whether the name has an extension at all. */
    public static function hasExtension(string $name): bool
    {
        return pathinfo($name, PATHINFO_EXTENSION) !== '';
    }

    public static function isImage(string $kind): bool
    {
        return in_array($kind, self::IMAGES, true);
    }

    /** "PDF", "JPEG", "PNG" or "WebP": the format's own name. */
    public static function label(string $kind): string
    {
        return match ($kind) {
            self::PDF => 'PDF',
            self::JPEG => 'JPEG',
            self::PNG => 'PNG',
            self::WEBP => 'WebP',
            default => throw new InvalidArgumentException('Not a kind of file FileKind knows.'),
        };
    }

    /** The extension a file of this kind is given when its name has none. */
    public static function extension(string $kind): string
    {
        return match ($kind) {
            self::PDF => 'pdf',
            self::JPEG => 'jpg',
            self::PNG => 'png',
            self::WEBP => 'webp',
            default => throw new InvalidArgumentException('Not a kind of file FileKind knows.'),
        };
    }

    /**
     * What bytes that are none of the four look like, as one of LOOKALIKES,
     * so a refusal can say "its contents are a ZIP archive". Only the
     * commonest kinds are named; anything else is null.
     */
    public static function lookalike(string $bytes): ?string
    {
        $start = substr($bytes, 0, 512);
        $text = ltrim(strtolower($start), "\xEF\xBB\xBF \t\r\n");
        $zip = str_starts_with($start, "PK\x03\x04");
        $box = strlen($start) >= 12 && substr($start, 4, 4) === 'ftyp' ? substr($start, 8, 4) : null;

        return match (true) {
            // Office files are ZIP archives; the part each kind always has names it.
            $zip && str_contains($bytes, 'word/document.xml') => 'word_document',
            $zip && str_contains($bytes, 'xl/workbook.xml') => 'excel_workbook',
            $zip && str_contains($bytes, 'ppt/presentation.xml') => 'powerpoint_presentation',
            $zip, str_starts_with($start, "PK\x05\x06") => 'zip_archive',
            str_starts_with($start, 'GIF87a'), str_starts_with($start, 'GIF89a') => 'gif_picture',
            str_starts_with($start, 'BM') && strlen($start) >= 14 => 'bmp_picture',
            str_starts_with($start, "II*\x00"), str_starts_with($start, "MM\x00*") => 'tiff_picture',
            in_array($box, ['heic', 'heix', 'mif1', 'msf1', 'heim', 'heis', 'hevc'], true) => 'heic_picture',
            in_array($box, ['avif', 'avis'], true) => 'avif_picture',
            $box !== null => 'video',
            str_starts_with($start, 'MZ'), str_starts_with($start, "\x7FELF") => 'program',
            str_starts_with($start, "\xD0\xCF\x11\xE0") => 'old_office_document',
            str_starts_with($start, "\x1F\x8B") => 'gzip_file',
            str_starts_with($start, 'Rar!') => 'rar_archive',
            str_starts_with($start, "7z\xBC\xAF") => '7zip_archive',
            str_starts_with($text, '<svg') || (str_starts_with($text, '<?xml') && str_contains($text, '<svg')) => 'svg_drawing',
            str_starts_with($text, '<!doctype html') || str_starts_with($text, '<html') => 'web_page',
            $start !== '' && preg_match('//u', $start) === 1 && preg_match('/[\x00-\x08\x0E-\x1F]/', $start) !== 1 => 'plain_text',
            default => null,
        };
    }
}
