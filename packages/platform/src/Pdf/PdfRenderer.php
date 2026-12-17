<?php

namespace Anvil\Platform\Pdf;

use Anvil\Core\Clock;
use Anvil\Platform\DataDirectory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Dompdf\Adapter\CPDF;
use Dompdf\Css\Stylesheet;
use Dompdf\Dompdf;
use Dompdf\Options;
use FilesystemIterator;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns an HTML page made by the application into the bytes of a PDF, on the
 * server, with dompdf (LGPL-2.1). The HTML never reaches a browser, so the
 * strict Content-Security-Policy of the pages does not apply to it and is not
 * loosened for it: the PDF is sent as a file, and its own HTML may use <style>.
 *
 * Made safe for documents that hold what people typed:
 *
 *  - nothing is fetched: remote resources are off and the only address dompdf
 *    may open is a data: URI. A stylesheet, an @import, an image or a font from
 *    http:, https: or file: is refused before any request or file read is made
 *    (an image is drawn as dompdf's "broken image" box). Only dompdf's own
 *    built-in stylesheet and font files are read;
 *  - no script runs: embedded PHP (<script type="text/php">) and the PDF's own
 *    JavaScript are both off;
 *  - one font that ships with dompdf, DejaVu Sans (Unicode, embedded as a
 *    subset), is the default, so the same document looks the same everywhere.
 *    A font family dompdf does not have falls back to it; the PDF base fonts
 *    (Helvetica, Times, Courier) are named, not embedded;
 *  - US Letter portrait unless the caller names another of dompdf's paper sizes
 *    or landscape;
 *  - the CSS the caller passes (the application's print styles) is read as
 *    author CSS before the document's own <style> elements, with the "print"
 *    media type, so @media print rules apply;
 *  - dompdf's working files (its font metrics cache, font subsets, image
 *    copies, and any font a document brings in with @font-face from a data:
 *    URI) go into a private folder made for each render, inside the data
 *    folder's "tmp" scratch folder unless the caller names another, and the
 *    folder is deleted afterwards. Nothing is ever written next to dompdf's own
 *    files.
 *
 * Deterministic: the same HTML, CSS, paper and moment give the same bytes. Two
 * things in a PDF are usually different every time: its creation and change
 * dates (set to $at, by default the moment of rendering, in UTC) and its file
 * identifier (dompdf makes it from the clock and a random number; here it is
 * the MD5 of the inputs and the moment). A test passes a fixed $at.
 */
final class PdfRenderer
{
    public const DEFAULT_PAPER = 'letter';

    public const DEFAULT_ORIENTATION = 'portrait';

    /** The default font, one of the fonts that ship with dompdf. */
    public const FONT = 'DejaVu Sans';

    /** The largest HTML, and the largest CSS, a render takes (16 MiB each). */
    public const MAX_INPUT_BYTES = 16777216;

    /** The working folders of renders start with this. */
    public const WORK_PREFIX = '.anvil-pdf-';

    /**
     * @param  string|null  $workFolder  where each render's private working folder is made; null means tmp/ in the data folder
     */
    public function __construct(private readonly ?string $workFolder = null) {}

    /** Whether dompdf is installed, so a PDF can be made here. */
    public static function isAvailable(): bool
    {
        return class_exists(Dompdf::class);
    }

    /**
     * The paper sizes dompdf knows by name ("letter", "legal", "a4" ...).
     *
     * @return list<string>
     */
    public static function paperSizes(): array
    {
        return self::isAvailable() ? array_keys(CPDF::$PAPER_SIZES) : [];
    }

    /**
     * Make a PDF and return its bytes.
     *
     * @param  string  $html  a whole HTML document, made by the application (escape what people typed, as for a page)
     * @param  string  $css  the application's print styles, or nothing
     * @param  string  $paper  one of paperSizes()
     * @param  string  $orientation  "portrait" or "landscape"
     * @param  CarbonInterface|null  $at  the creation date written into the PDF (null: now, in UTC)
     *
     * @throws PdfException
     */
    public function render(
        string $html,
        string $css = '',
        string $paper = self::DEFAULT_PAPER,
        string $orientation = self::DEFAULT_ORIENTATION,
        ?CarbonInterface $at = null,
    ): string {
        if (! self::isAvailable()) {
            throw new PdfException('The PDF library (dompdf) is not installed, so no PDF can be made here.');
        }

        if (! in_array($paper, self::paperSizes(), true)) {
            throw new PdfException('The paper size "'.(preg_match('/^[a-z0-9-]{1,20}$/D', $paper) === 1 ? $paper : '?').'" is not one the PDF library knows.');
        }

        if (! in_array($orientation, ['portrait', 'landscape'], true)) {
            throw new PdfException('The orientation of a PDF is "portrait" or "landscape".');
        }

        if (strlen($html) > self::MAX_INPUT_BYTES || strlen($css) > self::MAX_INPUT_BYTES) {
            throw new PdfException('The document is too large to be made into a PDF.');
        }

        $moment = CarbonImmutable::instance($at ?? Clock::utc())->setTimezone('UTC');
        $work = $this->makeWorkFolder();
        $dompdf = null;
        $canvas = null;

        // dompdf reports what it skips (a refused address, a font it cannot read) as PHP warnings, and
        // dompdf 3.1.6 also raises a warning of its own after refusing a CSS url() whose protocol is not
        // allowed (Stylesheet::resolve_url goes on to read the missing protocol's rules). Laravel turns every
        // warning into an exception, so while dompdf works, warnings, notices and deprecations are let go.
        // Anything worse goes to the handler that was there before.
        $previous = set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            if (($level & (E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
                return true;
            }

            return is_callable($previous) ? (bool) $previous($level, $message, $file, $line) : false;
        });

        try {
            $dompdf = new Dompdf(self::options($work));
            $dompdf->setPaper($paper, $orientation);
            $dompdf->loadHtml($html, 'UTF-8');

            if ($css !== '') {
                $dompdf->getCss()->load_css($css, Stylesheet::ORIG_AUTHOR);
            }

            $dompdf->render();

            $date = 'D:'.$moment->format('YmdHis')."+00'00'";
            $dompdf->addInfo('CreationDate', $date);
            $dompdf->addInfo('ModDate', $date);

            /** @var CPDF $canvas */
            $canvas = $dompdf->getCanvas();
            $canvas->get_cpdf()->fileIdentifier = md5(implode("\0", ['anvil-pdf', $html, $css, $paper, $orientation, $date]));

            $pdf = (string) $dompdf->output();
        } catch (PdfException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // The library's message can quote the document, so only its kind is kept.
            Log::error('A PDF could not be made.', ['error' => $exception::class]);

            throw new PdfException('The PDF could not be made. The application log has the kind of error.');
        } finally {
            restore_error_handler();

            // Let go of dompdf first: on Windows a font file it still holds open cannot be deleted.
            $dompdf = null;
            $canvas = null;
            gc_collect_cycles();

            self::deleteFolder($work);
        }

        if (! str_starts_with($pdf, '%PDF-')) {
            throw new PdfException('The PDF could not be made. The application log has the kind of error.');
        }

        return $pdf;
    }

    /**
     * The settings every render uses (see the class description).
     */
    public static function options(string $work): Options
    {
        $options = new Options;

        $options->setIsRemoteEnabled(false);
        $options->setAllowedRemoteHosts([]);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsPdfAEnabled(false);
        // data: URIs only. No http:, https:, file: or phar: resource is ever opened.
        $options->setAllowedProtocols(['data://']);
        // file: is not allowed at all; the "root" for local files is the empty working folder besides.
        $options->setChroot([$work]);
        // A font a document brings in with @font-face (from a data: URI) is installed here, with the list of
        // installed fonts, and goes when the render ends: nothing is added to dompdf's own font folder, and no
        // render sees a font another one brought. dompdf's bundled fonts are read from its own folder still.
        $options->setFontDir($work);
        $options->setFontCache($work);
        $options->setTempDir($work);
        $options->setLogOutputFile('');
        $options->setDefaultFont(self::FONT);
        $options->setDefaultMediaType('print');
        $options->setDefaultPaperSize(self::DEFAULT_PAPER);
        $options->setDefaultPaperOrientation(self::DEFAULT_ORIENTATION);
        $options->setIsFontSubsettingEnabled(true);
        $options->setPdfBackend('CPDF');

        return $options;
    }

    /** A new private folder for one render's working files. */
    private function makeWorkFolder(): string
    {
        $parent = $this->workFolder ?? DataDirectory::path('tmp');

        if (! is_dir($parent) && ! @mkdir($parent, 0700, true) && ! is_dir($parent)) {
            throw new PdfException('The folder for the PDF library\'s working files could not be made. Check that this site may write to its data folder.');
        }

        $folder = $parent.DIRECTORY_SEPARATOR.self::WORK_PREFIX.bin2hex(random_bytes(8));

        if (! @mkdir($folder, 0700)) {
            throw new PdfException('The folder for the PDF library\'s working files could not be made. Check that this site may write to its data folder.');
        }

        return $folder;
    }

    /** Delete a render's working folder and everything dompdf left in it. */
    private static function deleteFolder(string $folder): void
    {
        if (! is_dir($folder)) {
            return;
        }

        foreach (new FilesystemIterator($folder, FilesystemIterator::SKIP_DOTS) as $item) {
            $item->isDir() && ! $item->isLink() ? self::deleteFolder($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($folder);
    }
}
