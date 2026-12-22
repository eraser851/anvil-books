<?php

namespace Tests\Unit;

use Anvil\Platform\Files\CleanImage;
use Anvil\Platform\Files\FileKind;
use Anvil\Platform\Files\FileRefusedException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MakesImages;
use Tests\Support\MakesPhonePhotos;

/**
 * The shared picture cleaner (Books 0.8's receipts; plan X13): a picture kept
 * as evidence is drawn again before it is stored, so only its pixels are
 * kept. It stays the kind and the size it was, a phone photo is turned
 * upright, and whatever else the file carried is gone. Refusals carry a
 * reason name, never words. What it does on a PHP without gd is in
 * CleanImageWithoutGdTest.
 */
class CleanImageTest extends TestCase
{
    use MakesImages;
    use MakesPhonePhotos;

    /** A text no picture's own data holds, to look for in what comes out. */
    private const HIDDEN = 'hidden-text-4417';

    /** The segments a JPEG's picture is made of: JFIF header, tables, frame, restart interval and the scan. */
    private const JPEG_PICTURE_MARKERS = [0xE0, 0xDB, 0xC0, 0xC2, 0xC4, 0xDD, 0xDA];

    protected function setUp(): void
    {
        parent::setUp();

        if (! CleanImage::isAvailable()) {
            $this->markTestSkipped('PHP has no gd extension here, so pictures cannot be processed.');
        }
    }

    private function refusal(string $bytes, string $kind): FileRefusedException
    {
        try {
            CleanImage::reencode($bytes, $kind);
        } catch (FileRefusedException $refusal) {
            return $refusal;
        }

        $this->fail('The picture should have been refused.');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function kinds(): array
    {
        return [
            'a JPEG' => ['jpegImage', FileKind::JPEG, IMAGETYPE_JPEG],
            'a PNG' => ['pngImage', FileKind::PNG, IMAGETYPE_PNG],
            'a WebP' => ['webpImage', FileKind::WEBP, IMAGETYPE_WEBP],
        ];
    }

    #[DataProvider('kinds')]
    public function test_a_picture_stays_the_kind_and_the_size_it_was(string $maker, string $kind, int $type): void
    {
        if (! CleanImage::supports($kind)) {
            $this->markTestSkipped('This PHP\'s gd has no '.FileKind::label($kind).'.');
        }

        $result = CleanImage::reencode($this->$maker(120, 90), $kind);

        $this->assertSame($kind, FileKind::sniff($result));
        $this->assertSame(['width' => 120, 'height' => 90, 'type' => $type], $this->sizeOf($result));
    }

    public function test_the_same_picture_gives_the_same_bytes(): void
    {
        $photo = $this->withOrientation($this->quarteredJpeg(), 6);

        $this->assertSame(CleanImage::reencode($photo, FileKind::JPEG), CleanImage::reencode($photo, FileKind::JPEG));
    }

    public function test_only_pictures_are_drawn(): void
    {
        $this->assertTrue(CleanImage::supports(FileKind::JPEG));
        $this->assertTrue(CleanImage::supports(FileKind::PNG));
        $this->assertFalse(CleanImage::supports(FileKind::PDF));
        $this->assertFalse(CleanImage::supports('image/gif'));

        $this->expectException(InvalidArgumentException::class);
        CleanImage::reencode("%PDF-1.4\n", FileKind::PDF);
    }

    public function test_a_phone_photos_hidden_data_is_gone(): void
    {
        $photo = $this->withJpegSegment($this->jpegImage(), 0xED, 'Photoshop 3.0 '.self::HIDDEN.' caption');
        $photo = $this->withJpegSegment($photo, 0xE2, 'ICC_PROFILE '.self::HIDDEN.' profile');
        $photo = $this->withJpegSegment($photo, 0xFE, self::HIDDEN.' comment');
        $photo = $this->withOrientation($photo, 1, self::HIDDEN.' camera');

        $this->assertSame(4, substr_count($photo, self::HIDDEN), 'the test photo does carry the text four times');
        $this->assertSame([0xE1, 0xFE, 0xE2, 0xED], array_slice($this->jpegMarkers($photo), 0, 4));

        $result = CleanImage::reencode($photo, FileKind::JPEG);

        $this->assertStringNotContainsString(self::HIDDEN, $result);
        $this->assertStringNotContainsString('Exif', $result);
        $this->assertSame([], array_values(array_diff($this->jpegMarkers($result), self::JPEG_PICTURE_MARKERS)));
        $this->assertSame(['width' => 64, 'height' => 32, 'type' => IMAGETYPE_JPEG], $this->sizeOf($result));
    }

    public function test_a_pngs_text_is_gone_and_only_its_pictures_chunks_are_kept(): void
    {
        $source = $this->withPngTextChunk($this->pngImage(), 'Location', self::HIDDEN);
        $this->assertContains('tEXt', $this->pngChunkTypes($source), 'the test picture does carry a text chunk');

        $result = CleanImage::reencode($source, FileKind::PNG);

        $this->assertStringNotContainsString(self::HIDDEN, $result);
        $this->assertSame([], array_values(array_diff($this->pngChunkTypes($result), ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'])));
    }

    public function test_what_is_hidden_after_the_picture_is_gone(): void
    {
        $jpeg = CleanImage::reencode($this->jpegImage().self::HIDDEN.' after the picture', FileKind::JPEG);
        $png = CleanImage::reencode($this->pngImage().self::HIDDEN.' after the picture', FileKind::PNG);

        $this->assertStringNotContainsString(self::HIDDEN, $jpeg);
        $this->assertStringEndsWith("\xFF\xD9", $jpeg);
        $this->assertStringNotContainsString(self::HIDDEN, $png);
        $this->assertStringEndsWith('IEND'.pack('N', crc32('IEND')), $png);
    }

    public function test_a_pngs_colors_and_its_clear_parts_are_kept(): void
    {
        $result = CleanImage::reencode($this->pngImage(64, 32, transparent: true), FileKind::PNG);

        $this->assertSame([200, 30, 30, 0], $this->pixelOf($result, 0, 0));
        $this->assertSame([20, 70, 190, 0], $this->pixelOf($result, 63, 31));
        $this->assertSame(127, $this->pixelOf($result, 63, 0)[3], 'the clear corner is still clear');
    }

    public function test_a_png_with_a_palette_is_taken(): void
    {
        $image = imagecreate(40, 20);
        imagecolorallocate($image, 250, 250, 250);
        imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, 30, 120, 60));

        ob_start();
        imagepng($image);
        $palette = (string) ob_get_clean();

        $result = CleanImage::reencode($palette, FileKind::PNG);

        $this->assertSame(['width' => 40, 'height' => 20, 'type' => IMAGETYPE_PNG], $this->sizeOf($result));
        $this->assertSame([30, 120, 60, 0], $this->pixelOf($result, 5, 5));
        $this->assertSame([250, 250, 250, 0], $this->pixelOf($result, 30, 10));
    }

    /**
     * Each rotation flag, with the quarter of the stored picture that has to
     * end up top left, top right, bottom left and bottom right once the
     * picture is upright. The table is the flag's own meaning (flag 6: the
     * stored picture's first row is the right side of what was seen), written
     * out here by hand and not worked out by the code under test.
     *
     * @return array<string, array{0: int, 1: bool, 2: array<string, string>}>
     */
    public static function rotations(): array
    {
        $table = [
            1 => ['top left', 'top right', 'bottom left', 'bottom right'],
            2 => ['top right', 'top left', 'bottom right', 'bottom left'],
            3 => ['bottom right', 'bottom left', 'top right', 'top left'],
            4 => ['bottom left', 'bottom right', 'top left', 'top right'],
            5 => ['top left', 'bottom left', 'top right', 'bottom right'],
            6 => ['bottom left', 'top left', 'bottom right', 'top right'],
            7 => ['bottom right', 'top right', 'bottom left', 'top left'],
            8 => ['top right', 'bottom right', 'top left', 'bottom left'],
        ];
        $cases = [];

        foreach ($table as $flag => $quarters) {
            $expected = array_combine(['top left', 'top right', 'bottom left', 'bottom right'], $quarters);
            $cases['flag '.$flag] = [$flag, false, $expected];
            $cases['flag '.$flag.', the other byte order'] = [$flag, true, $expected];
        }

        return $cases;
    }

    /**
     * @param  array<string, string>  $expected
     */
    #[DataProvider('rotations')]
    public function test_a_photo_is_turned_upright_before_its_flag_is_dropped(int $flag, bool $bigEndian, array $expected): void
    {
        $photo = $this->withOrientation($this->quarteredJpeg(64, 32), $flag, bigEndian: $bigEndian);
        $this->assertSame($flag, CleanImage::orientation($photo), 'the test photo does carry the flag');

        $result = CleanImage::reencode($photo, FileKind::JPEG);

        $this->assertSame(1, CleanImage::orientation($result));
        $this->assertSame(
            $flag >= 5 ? ['width' => 32, 'height' => 64, 'type' => IMAGETYPE_JPEG] : ['width' => 64, 'height' => 32, 'type' => IMAGETYPE_JPEG],
            $this->sizeOf($result),
        );
        $this->assertSame($expected, $this->quartersOf($result));
    }

    public function test_a_photo_with_no_flag_or_a_flag_that_means_nothing_is_left_as_it_lies(): void
    {
        $plain = $this->quarteredJpeg();
        $upright = ['top left' => 'top left', 'top right' => 'top right', 'bottom left' => 'bottom left', 'bottom right' => 'bottom right'];

        $this->assertSame(1, CleanImage::orientation($plain));
        $this->assertSame(1, CleanImage::orientation($this->withOrientation($plain, 0)));
        $this->assertSame(1, CleanImage::orientation($this->withOrientation($plain, 9)));
        $this->assertSame(1, CleanImage::orientation($this->withJpegSegment($plain, 0xE1, "Exif\0\0cut")));
        $this->assertSame(1, CleanImage::orientation(''));
        $this->assertSame(1, CleanImage::orientation('not a picture at all'));

        $this->assertSame($upright, $this->quartersOf(CleanImage::reencode($plain, FileKind::JPEG)));
        $this->assertSame($upright, $this->quartersOf(CleanImage::reencode($this->withOrientation($plain, 9), FileKind::JPEG)));
    }

    public function test_bytes_that_only_start_like_a_picture_are_refused(): void
    {
        $refusal = $this->refusal(substr($this->jpegImage(), 0, 4).' not really a picture', FileKind::JPEG);

        $this->assertSame(FileRefusedException::UNREADABLE, $refusal->reason);
        $this->assertSame(['kind' => FileKind::JPEG], $refusal->details);
    }

    public function test_a_picture_of_another_kind_than_the_caller_says_is_refused(): void
    {
        $this->assertSame(FileRefusedException::UNREADABLE, $this->refusal($this->pngImage(), FileKind::JPEG)->reason);
        $this->assertSame(FileRefusedException::UNREADABLE, $this->refusal($this->jpegImage(), FileKind::PNG)->reason);
        $this->assertSame(FileRefusedException::UNREADABLE, $this->refusal($this->gifImage(), FileKind::PNG)->reason);
    }

    public function test_a_cut_off_picture_is_refused(): void
    {
        $png = $this->pngImage();
        $refusal = $this->refusal(substr($png, 0, intdiv(strlen($png), 2)), FileKind::PNG);

        $this->assertSame(FileRefusedException::UNDECODABLE, $refusal->reason);
        $this->assertSame(['kind' => FileKind::PNG], $refusal->details);
    }

    public function test_a_small_file_that_claims_to_be_a_huge_picture_is_refused_before_it_is_decoded(): void
    {
        $this->assertSame(50000000, CleanImage::MAX_PIXELS);

        $bomb = $this->pngClaiming($this->pngImage(), 10000, 6000);
        $this->assertLessThan(2048, strlen($bomb));

        $refusal = $this->refusal($bomb, FileKind::PNG);

        $this->assertSame(FileRefusedException::TOO_MANY_PIXELS, $refusal->reason);
        $this->assertSame(['kind' => FileKind::PNG, 'width' => 10000, 'height' => 6000, 'max_pixels' => 50000000], $refusal->details);
    }

    public function test_a_picture_that_would_not_fit_in_the_memory_left_is_refused(): void
    {
        $before = ini_get('memory_limit');

        // 48 MB more than is in use now: room for a small picture, not for 12 million pixels.
        ini_set('memory_limit', (string) (memory_get_usage() + 48 * 1024 * 1024));

        try {
            $refusal = $this->refusal($this->pngClaiming($this->pngImage(), 4000, 3000), FileKind::PNG);
            $small = CleanImage::reencode($this->pngImage(), FileKind::PNG);
        } finally {
            ini_set('memory_limit', (string) $before);
        }

        $this->assertSame(FileRefusedException::TOO_MANY_PIXELS, $refusal->reason);
        $this->assertSame(4000, $refusal->details['width']);
        $this->assertSame(FileKind::PNG, FileKind::sniff($small));
    }

    public function test_a_refusal_never_holds_any_of_the_file(): void
    {
        $refusal = $this->refusal(substr($this->jpegImage(), 0, 4).self::HIDDEN, FileKind::JPEG);

        $this->assertStringNotContainsString(self::HIDDEN, $refusal->getMessage());
        $this->assertStringNotContainsString(self::HIDDEN, (string) json_encode($refusal->details));
        $this->assertContains($refusal->reason, FileRefusedException::REASONS);
    }

    public function test_the_last_check_takes_only_whole_pictures(): void
    {
        $jpeg = $this->jpegImage();
        $png = $this->pngImage();

        $this->assertNull(CleanImage::onlyJpegPicture(null));
        $this->assertNull(CleanImage::onlyJpegPicture($png));
        $this->assertNull(CleanImage::onlyJpegPicture(substr($jpeg, 0, 12)), 'a JPEG cut off before its picture starts');
        $this->assertNull(CleanImage::onlyPngPicture(null));
        $this->assertNull(CleanImage::onlyPngPicture($jpeg));
        $this->assertNull(CleanImage::onlyPngPicture(substr($png, 0, strlen($png) - 12)), 'a PNG with no end chunk');

        // gd signs every JPEG it writes with a comment of its own; that goes too.
        $picture = (string) CleanImage::onlyJpegPicture($jpeg);
        $this->assertStringContainsString('CREATOR: gd-jpeg', $jpeg);
        $this->assertStringNotContainsString('CREATOR', $picture);
        $this->assertSame($this->sizeOf($jpeg), $this->sizeOf($picture));
        $this->assertSame($picture, CleanImage::onlyJpegPicture($this->withJpegSegment($jpeg, 0xFE, self::HIDDEN)));

        // gd may add a chunk for the picture's density; only the picture's own stay.
        $drawing = (string) CleanImage::onlyPngPicture($png);
        $this->assertSame(['IHDR', 'IDAT', 'IEND'], array_values(array_unique($this->pngChunkTypes($drawing))));
        $this->assertSame($this->pixelOf($png, 0, 0), $this->pixelOf($drawing, 0, 0));
        $this->assertSame($drawing, CleanImage::onlyPngPicture($this->withPngTextChunk($png, 'Comment', self::HIDDEN)));
    }
}
