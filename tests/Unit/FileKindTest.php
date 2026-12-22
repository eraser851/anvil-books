<?php

namespace Tests\Unit;

use Anvil\Platform\Files\FileKind;
use Anvil\Platform\Files\FileRefusedException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shared check of what kind a file is (Books 0.8's receipts; plan X13):
 * PDF, JPEG, PNG or WebP, read from the first bytes, with the name's
 * extension only having to agree. Refusals carry a reason name, never words.
 * A plain PHPUnit test: the class needs nothing from Laravel or an app.
 */
class FileKindTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

    private const PNG = "\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR";

    private const WEBP = "RIFF\x24\x00\x00\x00WEBPVP8 \x18\x00\x00\x00";

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function kinds(): array
    {
        return [
            'a PDF' => [self::PDF, FileKind::PDF],
            'a JPEG' => [self::JPEG, FileKind::JPEG],
            'a PNG' => [self::PNG, FileKind::PNG],
            'a WebP' => [self::WEBP, FileKind::WEBP],
        ];
    }

    #[DataProvider('kinds')]
    public function test_each_kind_is_read_from_its_bytes(string $bytes, string $kind): void
    {
        $this->assertSame($kind, FileKind::sniff($bytes));
        $this->assertSame($kind, FileKind::check($bytes, 'scan.'.FileKind::extension($kind)));
        $this->assertSame($kind, FileKind::check($bytes, 'SCAN.'.strtoupper(FileKind::extension($kind))), 'the extension in capitals');
        $this->assertSame(FileKind::isImage($kind), $kind !== FileKind::PDF);
    }

    public function test_every_extension_a_kind_goes_by_is_taken(): void
    {
        foreach (['a.pdf' => FileKind::PDF, 'a.jpg' => FileKind::JPEG, 'a.jpeg' => FileKind::JPEG, 'a.jpe' => FileKind::JPEG, 'a.jfif' => FileKind::JPEG, 'a.png' => FileKind::PNG, 'a.webp' => FileKind::WEBP, 'b.tar.Pdf' => FileKind::PDF] as $name => $kind) {
            $this->assertSame($kind, FileKind::fromName($name), $name);
        }

        foreach (['a.txt', 'a.gif', 'a', 'pdf', 'a.pdf.exe'] as $name) {
            $this->assertNull(FileKind::fromName($name), $name);
        }
    }

    public function test_bytes_that_only_start_like_a_kind_are_none(): void
    {
        $this->assertNull(FileKind::sniff(''));
        $this->assertNull(FileKind::sniff('%PDF'), 'no dash');
        $this->assertNull(FileKind::sniff("\xFF\xD8"), 'too short for a JPEG');
        $this->assertNull(FileKind::sniff("\x89PNG\r\n"), 'a PNG signature cut short');
        $this->assertNull(FileKind::sniff('RIFFxxxxWAVEfmt '), 'a RIFF file that is a sound');
        $this->assertNull(FileKind::sniff('RIFFxxxxWEB'), 'a RIFF file cut short');
        $this->assertNull(FileKind::sniff(' %PDF-1.4'), 'a kind is read from the first byte');
    }

    public function test_a_name_with_no_extension_is_taken_and_can_be_given_one(): void
    {
        $this->assertSame(FileKind::PDF, FileKind::check(self::PDF, 'scan'));
        $this->assertFalse(FileKind::hasExtension('scan'));
        $this->assertSame(['pdf', 'jpg', 'png', 'webp'], array_map(FileKind::extension(...), FileKind::ALL));
        $this->assertSame(['PDF', 'JPEG', 'PNG', 'WebP'], array_map(FileKind::label(...), FileKind::ALL));
    }

    public function test_a_name_that_says_another_of_the_kinds_is_refused(): void
    {
        $refusal = $this->refusal(self::PNG, 'scan.pdf');

        $this->assertSame(FileRefusedException::NAME_DISAGREES, $refusal->reason);
        $this->assertSame(['kind' => FileKind::PNG, 'named' => FileKind::PDF], $refusal->details);

        $this->assertSame(['kind' => FileKind::JPEG, 'named' => FileKind::WEBP], $this->refusal(self::JPEG, 'photo.webp')->details);
    }

    public function test_a_name_whose_extension_is_none_of_the_kinds_is_refused(): void
    {
        foreach (['notes.txt', 'receipt.gif', 'receipt.pdf.exe'] as $name) {
            $refusal = $this->refusal(self::PDF, $name);

            $this->assertSame(FileRefusedException::NAME_UNKNOWN_KIND, $refusal->reason, $name);
            $this->assertSame(['kind' => FileKind::PDF], $refusal->details, $name);
        }
    }

    public function test_bytes_of_no_known_kind_are_refused_with_what_they_look_like(): void
    {
        $refusal = $this->refusal("PK\x05\x06".str_repeat("\x00", 18), 'receipt.pdf');
        $this->assertSame(FileRefusedException::UNKNOWN_KIND, $refusal->reason);
        $this->assertSame(['named' => FileKind::PDF, 'looks_like' => 'zip_archive'], $refusal->details);

        $refusal = $this->refusal("GIF89a\x01\x00\x01\x00", 'animation.gif');
        $this->assertSame(['named' => null, 'looks_like' => 'gif_picture'], $refusal->details);

        $refusal = $this->refusal("\x00\x01\x02\x03 something", 'mystery');
        $this->assertSame(['named' => null, 'looks_like' => null], $refusal->details);

        // A page or a drawing dressed as a picture is refused by its contents, whatever the name says.
        $this->assertSame('web_page', $this->refusal('<!DOCTYPE html><html><body>ANVIL-MARKER-7f3a</body></html>', 'page.jpg')->details['looks_like']);
        $this->assertSame('svg_drawing', $this->refusal('<svg xmlns="http://www.w3.org/2000/svg"><title>ANVIL-MARKER-7f3a</title></svg>', 'drawing.png')->details['looks_like']);
    }

    public function test_an_empty_file_is_refused(): void
    {
        $refusal = $this->refusal('', 'empty.pdf');

        $this->assertSame(FileRefusedException::EMPTY, $refusal->reason);
        $this->assertSame([], $refusal->details);
    }

    public function test_the_message_is_for_the_log_and_holds_neither_name_nor_contents(): void
    {
        $refusal = $this->refusal('<html>secret-looking words</html>', 'Private Name.jpg');

        $this->assertSame('The file was refused: unknown_kind.', $refusal->getMessage());
        $this->assertContains($refusal->reason, FileRefusedException::REASONS);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function lookalikes(): array
    {
        $zip = "PK\x03\x04".str_repeat("\x00", 26);

        return [
            'Word' => [$zip.'word/document.xml', 'word_document'],
            'Excel' => [$zip.'xl/workbook.xml', 'excel_workbook'],
            'PowerPoint' => [$zip.'ppt/presentation.xml', 'powerpoint_presentation'],
            'ZIP' => [$zip.'readme.txt', 'zip_archive'],
            'empty ZIP' => ["PK\x05\x06".str_repeat("\x00", 18), 'zip_archive'],
            'GIF87a' => ["GIF87a\x01\x00\x01\x00", 'gif_picture'],
            'BMP' => ['BM'.str_repeat("\x00", 20), 'bmp_picture'],
            'TIFF little-endian' => ["II*\x00\x08\x00\x00\x00", 'tiff_picture'],
            'TIFF big-endian' => ["MM\x00*\x00\x00\x00\x08", 'tiff_picture'],
            'HEIC' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00", 'heic_picture'],
            'AVIF' => ["\x00\x00\x00\x1CftypavifX\x00\x00\x00", 'avif_picture'],
            'MP4' => ["\x00\x00\x00\x18ftypisom\x00\x00\x02\x00", 'video'],
            'Windows program' => ["MZ\x90\x00\x03\x00", 'program'],
            'Linux program' => ["\x7FELF\x02\x01\x01", 'program'],
            'old Office' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 'old_office_document'],
            'gzip' => ["\x1F\x8B\x08\x00", 'gzip_file'],
            'RAR' => ["Rar!\x1A\x07\x00", 'rar_archive'],
            '7-Zip' => ["7z\xBC\xAF\x27\x1C", '7zip_archive'],
            'SVG with an XML line' => ["\xEF\xBB\xBF<?xml version=\"1.0\"?>\n<svg/>", 'svg_drawing'],
            'web page' => ["  \n<HTML><body>", 'web_page'],
            'plain text' => ["Date,Amount\n2026-12-01,12.50\n", 'plain_text'],
            'unknown binary' => ["\x00\x01\x02\x03\x04", null],
        ];
    }

    #[DataProvider('lookalikes')]
    public function test_what_unknown_bytes_look_like(string $bytes, ?string $name): void
    {
        $this->assertNull(FileKind::sniff($bytes));
        $this->assertSame($name, FileKind::lookalike($bytes));
    }

    public function test_every_lookalike_name_is_listed_and_proved(): void
    {
        $proved = array_values(array_unique(array_filter(array_column(self::lookalikes(), 1))));

        sort($proved);
        $listed = FileKind::LOOKALIKES;
        sort($listed);

        $this->assertSame($listed, $proved);
    }

    public function test_a_kind_that_is_none_of_the_four_is_a_mistake_in_the_caller(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FileKind::extension('image/gif');
    }

    public function test_a_label_for_a_kind_that_is_none_of_the_four_is_a_mistake_too(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FileKind::label('text/plain');
    }

    private function refusal(string $bytes, string $name): FileRefusedException
    {
        try {
            FileKind::check($bytes, $name);
        } catch (FileRefusedException $refusal) {
            return $refusal;
        }

        $this->fail($name.' should have been refused.');
    }
}
