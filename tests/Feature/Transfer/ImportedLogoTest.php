<?php

namespace Tests\Feature\Transfer;

use Anvil\Platform\Branding;
use Anvil\Platform\InstallState;
use Anvil\Platform\LogoImage;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\TransferException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesImages;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * The logo an export (or a backup, which holds an export) carries is not
 * trusted any more than a logo someone uploads: it is drawn again as a new PNG
 * (Anvil\Platform\LogoImage), and that new picture is what is stored. A file
 * that is not a picture is refused, and whatever a picture carried besides its
 * pixels is gone.
 */
class ImportedLogoTest extends TestCase
{
    use MakesImages;
    use MovesAnInstall;
    use RunsOnEngines;

    private const PAYLOAD = '<?php echo "anvil-polyglot-marker"; ?><script>alert("anvil-polyglot-marker")</script>';

    protected function setUp(): void
    {
        parent::setUp();

        if (! LogoImage::isAvailable()) {
            $this->markTestSkipped('PHP has no gd extension here, so pictures cannot be processed.');
        }
    }

    /** A good export from a filled install that is then wiped, with its logo replaced. */
    private function exportWithLogo(string $logo): string
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $zip = $this->exportInstall();

        $this->wipeInstall();

        return $this->rewriteZip($zip, function (array &$entries) use ($logo): void {
            $this->replaceFile($entries, 'data/branding/logo.png', $logo);
        });
    }

    private function storedLogo(): string
    {
        return (string) file_get_contents(app(Branding::class)->logoPath());
    }

    private function assertRefusedAndNothingKept(string $zip, string $phrase): void
    {
        $before = $this->stateOfInstall();

        try {
            app(Importer::class)->importFile($zip, $this->ownDatabaseSection());
            $this->fail('The import was not refused.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString($phrase, $exception->getMessage());
        }

        $this->assertSame($before, $this->stateOfInstall(), 'a refused import changed something');
        $this->assertFileDoesNotExist(app(Branding::class)->logoPath());
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    public function test_a_file_that_is_not_a_picture_is_refused(): void
    {
        $zip = $this->exportWithLogo(self::PAYLOAD);

        $this->assertRefusedAndNothingKept($zip, 'The logo in this export is not a PNG picture');
    }

    public function test_a_file_that_only_starts_like_a_png_is_refused(): void
    {
        // A real PNG header that says "64 by 32", then no picture at all: it reads as a PNG until it is drawn.
        $zip = $this->exportWithLogo(substr($this->pngImage(), 0, 33).self::PAYLOAD);

        $this->assertRefusedAndNothingKept($zip, 'The logo in this export');
    }

    public function test_a_picture_with_something_else_after_it_is_drawn_again_without_it(): void
    {
        // A polyglot: a whole, valid PNG, and then a script that a server or a browser might run.
        $picture = $this->pngImage(40, 20);
        $zip = $this->exportWithLogo($picture.self::PAYLOAD);

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $stored = $this->storedLogo();

        $this->assertStringNotContainsString('anvil-polyglot-marker', $stored);
        $this->assertStringNotContainsString('<?php', $stored);
        $this->assertSame(['width' => 40, 'height' => 20, 'type' => IMAGETYPE_PNG], $this->sizeOf($stored));
        $this->assertSame($this->pixelOf($picture, 3, 3), $this->pixelOf($stored, 3, 3));
        $this->assertStringEndsWith("IEND\xAE\x42\x60\x82", $stored, 'something follows the end of the picture');
    }

    public function test_a_picture_with_text_hidden_inside_it_is_drawn_again_without_it(): void
    {
        $zip = $this->exportWithLogo($this->withPngTextChunk($this->pngImage(40, 20), 'Comment', self::PAYLOAD));

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $stored = $this->storedLogo();

        $this->assertStringNotContainsString('anvil-polyglot-marker', $stored);
        $this->assertSame([], array_values(array_diff($this->pngChunkTypes($stored), ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'])));
    }

    public function test_what_is_stored_is_what_an_upload_of_the_same_picture_stores(): void
    {
        $picture = $this->pngImage(40, 20, transparent: true);
        $zip = $this->exportWithLogo($picture.self::PAYLOAD);

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $path = $this->scratch().DIRECTORY_SEPARATOR.'uploaded.png';
        file_put_contents($path, $picture);

        $this->assertSame(LogoImage::reencode($path), $this->storedLogo());
    }

    public function test_a_clean_logo_comes_through_unchanged(): void
    {
        // What Branding stored in the old install was drawn by the same code, so drawing it again changes nothing.
        $path = $this->scratch().DIRECTORY_SEPARATOR.'first.png';
        file_put_contents($path, $this->pngImage(40, 20));
        $clean = LogoImage::reencode($path);

        $zip = $this->exportWithLogo($clean);

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame($clean, $this->storedLogo());
    }

    public function test_where_pictures_cannot_be_processed_the_logo_is_left_out_and_said_so(): void
    {
        // A server without PHP's gd extension cannot draw the logo again, so it does not keep it at all.
        [$png, $note] = Importer::checkedLogo($this->pngImage(40, 20).self::PAYLOAD, canProcess: false);

        $this->assertNull($png);
        $this->assertStringContainsString('The logo was not brought in', (string) $note);

        [$png, $note] = Importer::checkedLogo($this->pngImage(40, 20).self::PAYLOAD, canProcess: true);

        $this->assertNotNull($png);
        $this->assertNull($note);
        $this->assertStringNotContainsString('anvil-polyglot-marker', (string) $png);
    }
}
