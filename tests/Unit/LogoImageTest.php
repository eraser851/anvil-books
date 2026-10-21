<?php

namespace Tests\Unit;

use Anvil\Platform\InvalidLogoException;
use Anvil\Platform\LogoImage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesImages;
use Tests\TestCase;

/**
 * Turning an uploaded picture into the stored logo: checked from its contents,
 * redrawn as a PNG, capped in size, with nothing else carried over.
 */
class LogoImageTest extends TestCase
{
    use MakesImages;

    protected function setUp(): void
    {
        parent::setUp();

        if (! LogoImage::isAvailable()) {
            $this->markTestSkipped('PHP has no gd extension here, so pictures cannot be processed.');
        }
    }

    /** Write a file in the test's scratch folder and return its path. */
    private function file(string $contents, string $name = 'upload.png'): string
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, $contents);

        return $path;
    }

    private function refusal(string $contents, string $name = 'upload.png'): string
    {
        try {
            LogoImage::reencode($this->file($contents, $name));
        } catch (InvalidLogoException $exception) {
            return $exception->getMessage();
        }

        $this->fail('The picture should have been refused.');
    }

    public function test_the_limits_are_one_megabyte_and_1024_pixels(): void
    {
        $this->assertSame(1024 * 1024, LogoImage::MAX_BYTES);
        $this->assertSame(1024, LogoImage::MAX_SIDE);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedKinds(): array
    {
        return [
            'a PNG' => ['pngImage'],
            'a JPEG' => ['jpegImage'],
            'a WebP' => ['webpImage'],
        ];
    }

    #[DataProvider('acceptedKinds')]
    public function test_a_png_jpeg_or_webp_comes_out_as_a_png(string $maker): void
    {
        $result = LogoImage::reencode($this->file($this->$maker(80, 40)));

        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $result);
        $this->assertSame(['width' => 80, 'height' => 40, 'type' => IMAGETYPE_PNG], $this->sizeOf($result));
    }

    public function test_the_kind_comes_from_the_contents_and_not_from_the_name(): void
    {
        // A real JPEG called .png, and a real PNG called .jpg and .txt, are all fine.
        foreach ([[$this->jpegImage(), 'photo.png'], [$this->pngImage(), 'logo.jpg'], [$this->pngImage(), 'logo.txt'], [$this->webpImage(), 'logo']] as [$contents, $name]) {
            $result = LogoImage::reencode($this->file($contents, $name));

            $this->assertSame(IMAGETYPE_PNG, $this->sizeOf($result)['type'], $name);
        }
    }

    public function test_a_larger_picture_is_scaled_to_fit_1024_pixels_keeping_its_shape(): void
    {
        $result = LogoImage::reencode($this->file($this->pngImage(3000, 1500)));

        $this->assertSame(['width' => 1024, 'height' => 512, 'type' => IMAGETYPE_PNG], $this->sizeOf($result));
    }

    public function test_a_tall_picture_is_capped_on_its_height(): void
    {
        $result = LogoImage::reencode($this->file($this->jpegImage(900, 2400)));

        $this->assertSame(['width' => 384, 'height' => 1024, 'type' => IMAGETYPE_PNG], $this->sizeOf($result));
    }

    public function test_the_longest_side_is_never_more_than_1024(): void
    {
        foreach ([[1025, 10], [1024, 1024], [1500, 1499], [4000, 3], [7, 3000]] as [$width, $height]) {
            $size = $this->sizeOf(LogoImage::reencode($this->file($this->pngImage($width, $height))));

            $this->assertLessThanOrEqual(1024, max($size['width'], $size['height']), "{$width}x{$height}");
            $this->assertGreaterThanOrEqual(1, min($size['width'], $size['height']), "{$width}x{$height}");
        }
    }

    public function test_a_small_picture_is_never_scaled_up(): void
    {
        $size = $this->sizeOf(LogoImage::reencode($this->file($this->pngImage(48, 20))));

        $this->assertSame(48, $size['width']);
        $this->assertSame(20, $size['height']);
    }

    public function test_a_picture_exactly_1024_wide_is_kept_as_it_is(): void
    {
        $size = $this->sizeOf(LogoImage::reencode($this->file($this->pngImage(1024, 100))));

        $this->assertSame(1024, $size['width']);
        $this->assertSame(100, $size['height']);
    }

    public function test_transparency_is_kept_when_the_picture_is_scaled_and_when_it_is_not(): void
    {
        // Pixel (60, 5) is in the clear part of the drawing, and (0, 0) in the solid block.
        foreach ([[64, 32], [2048, 1024]] as [$width, $height]) {
            $result = LogoImage::reencode($this->file($this->pngImage($width, $height, transparent: true)));

            $clear = $this->pixelOf($result, intdiv($this->sizeOf($result)['width'] * 15, 16), 1);
            $solid = $this->pixelOf($result, 1, 1);

            $this->assertSame(127, $clear[3], "{$width}x{$height}: the clear part is still clear");
            $this->assertSame(0, $solid[3], "{$width}x{$height}: the solid part is still solid");
            $this->assertEqualsWithDelta(200, $solid[0], 3, "{$width}x{$height}: colors are kept");
        }
    }

    public function test_the_colors_of_an_unscaled_picture_are_kept_exactly(): void
    {
        $result = LogoImage::reencode($this->file($this->pngImage(64, 32)));

        $this->assertSame([200, 30, 30, 0], $this->pixelOf($result, 1, 1));
        $this->assertSame([20, 70, 190, 0], $this->pixelOf($result, 62, 30));
    }

    public function test_a_palette_png_is_accepted(): void
    {
        $image = imagecreate(40, 20);
        imagecolorallocate($image, 255, 255, 255);
        imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, 10, 120, 40));
        ob_start();
        imagepng($image);

        $result = LogoImage::reencode($this->file((string) ob_get_clean()));

        $this->assertSame(['width' => 40, 'height' => 20, 'type' => IMAGETYPE_PNG], $this->sizeOf($result));
        $this->assertSame([10, 120, 40, 0], $this->pixelOf($result, 2, 2));
    }

    public function test_metadata_in_a_png_is_removed(): void
    {
        $source = $this->withPngTextChunk($this->pngImage(), 'Location', 'secret-place-4417');
        $this->assertContains('tEXt', $this->pngChunkTypes($source), 'the test picture does carry a text chunk');

        $result = LogoImage::reencode($this->file($source));

        $this->assertStringNotContainsString('secret-place-4417', $result);
        $this->assertNotContains('tEXt', $this->pngChunkTypes($result));
        $this->assertSame([], array_values(array_diff($this->pngChunkTypes($result), ['IHDR', 'IDAT', 'IEND'])));
    }

    public function test_metadata_in_a_jpeg_is_removed(): void
    {
        $source = $this->withJpegExif($this->withJpegComment($this->jpegImage(), 'secret-comment-4417'), 'camera-serial-4417 GPS-4417');
        $this->assertStringContainsString('secret-comment-4417', $source);
        $this->assertStringContainsString('camera-serial-4417', $source);

        $result = LogoImage::reencode($this->file($source));

        $this->assertStringNotContainsString('secret-comment-4417', $result);
        $this->assertStringNotContainsString('camera-serial-4417', $result);
        $this->assertStringNotContainsString('Exif', $result);
        $this->assertSame([], array_values(array_diff($this->pngChunkTypes($result), ['IHDR', 'IDAT', 'IEND'])));
    }

    public function test_data_hidden_after_the_picture_is_removed(): void
    {
        $result = LogoImage::reencode($this->file($this->pngImage().'<?php echo "hidden-payload-4417"; ?>'));

        $this->assertStringNotContainsString('hidden-payload-4417', $result);
        $this->assertStringNotContainsString('<?php', $result);
        $this->assertStringEndsWith('IEND'.pack('N', crc32('IEND')), $result);
    }

    public function test_a_text_file_called_png_is_refused(): void
    {
        $message = $this->refusal('This is only text, not a picture.', 'logo.png');

        $this->assertSame('The file is not a PNG, JPEG or WebP picture. Choose another file.', $message);
    }

    public function test_html_script_and_svg_files_are_refused_whatever_they_are_called(): void
    {
        foreach ([
            ['<html><script>alert(1)</script></html>', 'logo.png'],
            ['<?php echo "x";', 'logo.png'],
            ['<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>', 'logo.png'],
            ['<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>', 'logo.svg'],
        ] as [$contents, $name]) {
            $this->assertStringContainsString('not a PNG, JPEG or WebP', $this->refusal($contents, $name), $name);
        }
    }

    public function test_a_real_gif_is_refused_even_when_called_png(): void
    {
        $this->assertStringContainsString('not a PNG, JPEG or WebP', $this->refusal($this->gifImage(), 'logo.png'));
    }

    public function test_an_empty_file_is_refused(): void
    {
        $this->assertStringContainsString('empty', $this->refusal(''));
    }

    public function test_a_missing_file_is_refused(): void
    {
        $this->expectException(InvalidLogoException::class);

        LogoImage::reencode($this->dataDirectory().DIRECTORY_SEPARATOR.'nothing-here.png');
    }

    public function test_a_file_over_one_megabyte_is_refused(): void
    {
        // A real PNG with a lot of text after it is over the limit even though the picture is tiny.
        $big = $this->pngImage().str_repeat('x', LogoImage::MAX_BYTES);

        $this->assertSame('The logo is larger than 1 MB. Choose a smaller picture.', $this->refusal($big));
    }

    public function test_a_file_of_exactly_one_megabyte_is_not_refused_for_its_size(): void
    {
        $png = $this->pngImage();
        $exact = $png.str_repeat("\0", LogoImage::MAX_BYTES - strlen($png));

        $this->assertSame(LogoImage::MAX_BYTES, strlen($exact));
        $this->assertStringStartsWith("\x89PNG", LogoImage::reencode($this->file($exact)));
    }

    public function test_a_cut_off_png_is_refused(): void
    {
        $png = $this->pngImage(200, 200);

        $this->assertStringContainsString('could not be read', $this->refusal(substr($png, 0, (int) (strlen($png) / 2))));
    }

    public function test_a_png_with_only_a_header_is_refused(): void
    {
        $this->assertStringContainsString('could not be read', $this->refusal(substr($this->pngImage(), 0, 33)));
    }

    public function test_a_small_file_that_claims_to_be_a_huge_picture_is_refused_before_it_is_decoded(): void
    {
        $bomb = $this->pngClaiming($this->pngImage(), 20000, 20000);

        $this->assertLessThan(1000, strlen($bomb));
        $this->assertSame(['width' => 20000, 'height' => 20000, 'type' => IMAGETYPE_PNG], $this->sizeOf($bomb));

        $this->assertSame('The picture has too many pixels (the limit is 16 million). Choose a smaller picture.', $this->refusal($bomb));
    }

    public function test_a_picture_just_over_the_pixel_limit_is_refused(): void
    {
        $this->assertStringContainsString('too many pixels', $this->refusal($this->pngClaiming($this->pngImage(), 4001, 4000)));
    }

    public function test_the_refusals_never_repeat_the_file_name_or_contents(): void
    {
        $message = $this->refusal('secret-contents-4417', 'secret-name-4417.png');

        $this->assertStringNotContainsString('secret-contents-4417', $message);
        $this->assertStringNotContainsString('secret-name-4417', $message);
    }

    public function test_the_same_picture_gives_the_same_logo(): void
    {
        $path = $this->file($this->jpegImage(300, 200));

        $this->assertSame(LogoImage::reencode($path), LogoImage::reencode($path));
    }

    public function test_the_source_file_is_left_alone(): void
    {
        $source = $this->withPngTextChunk($this->pngImage(), 'Location', 'kept-in-the-source');
        $path = $this->file($source);

        LogoImage::reencode($path);

        $this->assertSame($source, file_get_contents($path));
    }
}
