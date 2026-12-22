<?php

namespace App\Expenses;

use Anvil\Platform\Files\CleanImage;
use Anvil\Platform\Files\FileKind;
use Anvil\Platform\Files\FileRefusedException;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use Closure;

/**
 * What a file must be to be kept as a receipt (the expenses plan's section H):
 * a PDF, JPEG, PNG or WebP by its bytes, with a name that says the same, up to
 * the store's 10 MB. A picture is drawn again (Anvil\Platform\Files\CleanImage),
 * so where a photo was taken and the camera's details are never stored; without
 * PHP's gd extension every picture is refused and a PDF is still taken. It
 * reads no table and stores nothing.
 */
final class ReceiptFiles
{
    /** The longest name kept: receipts.name's length. */
    private const NAME_LIMIT = 255;

    /** What a file of another kind is called, by FileKind::lookalike(). */
    private const LOOKS_LIKE = [
        'word_document' => 'a Word document',
        'excel_workbook' => 'an Excel workbook',
        'powerpoint_presentation' => 'a PowerPoint presentation',
        'zip_archive' => 'a ZIP archive',
        'gif_picture' => 'a GIF picture',
        'bmp_picture' => 'a BMP picture',
        'tiff_picture' => 'a TIFF picture',
        'heic_picture' => 'a HEIC picture, as some phones take them',
        'avif_picture' => 'an AVIF picture',
        'video' => 'a video',
        'program' => 'a program',
        'old_office_document' => 'an older Office document',
        'gzip_file' => 'a gzip file',
        'rar_archive' => 'a RAR archive',
        '7zip_archive' => 'a 7-Zip archive',
        'svg_drawing' => 'an SVG drawing',
        'web_page' => 'a web page',
        'plain_text' => 'plain text',
    ];

    /** @param (Closure(string, string): string)|null $clean draws a picture's bytes, of a kind, again; CleanImage unless a test says otherwise */
    public function __construct(private readonly ?Closure $clean = null) {}

    /** The file as it would be kept, or why it can't be. */
    public function check(string $name, string $bytes): ReceiptFile|Refusal
    {
        $name = self::name($name);
        $shown = $name === '' ? 'The file' : $name;

        // First, so that a file too large to keep is not read any further.
        if (strlen($bytes) > ReceiptStore::store()->maxBytes) {
            return self::tooLarge("{$shown} is ".self::megabytes(strlen($bytes)));
        }

        try {
            $kind = FileKind::check($bytes, $name);

            if (FileKind::isImage($kind)) {
                $bytes = $this->clean === null ? CleanImage::reencode($bytes, $kind) : ($this->clean)($bytes, $kind);
            }
        } catch (FileRefusedException $refused) {
            return self::refusal($refused, $shown);
        }

        // A picture can grow when it is drawn again.
        if (strlen($bytes) > ReceiptStore::store()->maxBytes) {
            return self::tooLarge("{$shown} is ".self::megabytes(strlen($bytes)).' once it is drawn again to be stored');
        }

        return new ReceiptFile(self::withExtension($name, $kind), $kind, $bytes);
    }

    /** The name the file came with, without a folder or anything that can't be seen. */
    private static function name(string $given): string
    {
        $name = mb_scrub(str_replace('\\', '/', $given), 'UTF-8');
        $name = substr($name, (int) strrpos('/'.$name, '/'));

        return trim((string) preg_replace('/\p{C}+/u', '', $name));
    }

    /** The name as kept: given an extension when it has none, and shortened before it when it is too long. */
    private static function withExtension(string $name, string $kind): string
    {
        $extension = FileKind::hasExtension($name) ? pathinfo($name, PATHINFO_EXTENSION) : FileKind::extension($kind);
        $stem = FileKind::hasExtension($name) ? mb_substr($name, 0, -mb_strlen($extension) - 1) : rtrim($name, '.');

        return mb_substr($stem === '' ? 'receipt' : $stem, 0, self::NAME_LIMIT - mb_strlen($extension) - 1).'.'.$extension;
    }

    private static function tooLarge(string $what): Refusal
    {
        return Refusal::of(Reasons::RECEIPT_TOO_LARGE, "{$what}. A receipt is at most ".intdiv(ReceiptStore::store()->maxBytes, 1048576).' MB.');
    }

    /** "12.0 MB", rounded up, so a file just over the limit never reads as the limit. */
    private static function megabytes(int $bytes): string
    {
        $tenths = intdiv($bytes * 10 + 1048575, 1048576);

        return intdiv($tenths, 10).'.'.($tenths % 10).' MB';
    }

    private static function refusal(FileRefusedException $refused, string $name): Refusal
    {
        $kind = isset($refused->details['kind']) ? FileKind::label((string) $refused->details['kind']) : '';
        $rename = isset($refused->details['kind']) ? '.'.FileKind::extension((string) $refused->details['kind']) : '';
        $named = isset($refused->details['named']) ? FileKind::label((string) $refused->details['named']) : null;
        $looks = self::LOOKS_LIKE[$refused->details['looks_like'] ?? ''] ?? null;

        return match ($refused->reason) {
            FileRefusedException::EMPTY => Refusal::of(Reasons::RECEIPT_KIND, "{$name} is empty."),
            FileRefusedException::UNKNOWN_KIND => Refusal::of(Reasons::RECEIPT_KIND, match (true) {
                $named !== null && $looks !== null => "{$name} is named as a {$named}, but its contents are {$looks}.",
                $named !== null => "{$name} is named as a {$named}, but its contents are not.",
                $looks !== null => "{$name} is {$looks}.",
                default => "{$name} is not a kind of file kept as a receipt.",
            }.' A receipt is a PDF, JPEG, PNG or WebP file.'),
            FileRefusedException::NAME_UNKNOWN_KIND => Refusal::of(Reasons::RECEIPT_NAME_DISAGREES, "{$name} is a {$kind}, but its name doesn't say so. Rename it to end in {$rename}, then add it again."),
            FileRefusedException::NAME_DISAGREES => Refusal::of(Reasons::RECEIPT_NAME_DISAGREES, "{$name} is named as a {$named}, but it is a {$kind}. Rename it to end in {$rename}, then add it again."),
            FileRefusedException::NO_IMAGE_SUPPORT => Refusal::of(Reasons::RECEIPT_PICTURES_UNAVAILABLE, "{$name} is a picture, and this server can't draw a {$kind} again before storing it, which is how the place a photo was taken is left out. Its PHP needs the gd extension. A PDF can still be added."),
            FileRefusedException::TOO_MANY_PIXELS => Refusal::of(Reasons::RECEIPT_PICTURE_REFUSED, "{$name} is {$refused->details['width']} by {$refused->details['height']} pixels, too large a picture for this server to draw again. Make it smaller, or add it as a PDF."),
            default => Refusal::of(Reasons::RECEIPT_PICTURE_REFUSED, "{$name} can't be read as a {$kind} picture. It may be damaged, cut short or animated. Open it and save it again, or add it as a PDF."),
        };
    }
}
