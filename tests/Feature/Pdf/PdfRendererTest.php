<?php

namespace Tests\Feature\Pdf;

use Anvil\Platform\DataDirectory;
use Anvil\Platform\Pdf\PdfException;
use Anvil\Platform\Pdf\PdfRenderer;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Tests\TestCase;

/**
 * The shared PDF service: what it makes (a real PDF on US Letter, with the text
 * in it), that it is the same every time for the same input, and what it never
 * does (fetch anything, read a local file, run a script, write next to the
 * library's own files).
 *
 * The PDFs are read here without a PDF library: the page objects and boxes are
 * found in the file as text, and the text of the pages is taken out of the
 * compressed content streams (dompdf writes it as UTF-16 in TJ strings).
 */
class PdfRendererTest extends TestCase
{
    private const AT = '2026-10-20 12:00:00';

    private function renderer(): PdfRenderer
    {
        return new PdfRenderer;
    }

    private function at(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::AT, 'UTC');
    }

    private function page(string $body, string $head = ''): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Test document</title>'.$head.'</head><body>'.$body.'</body></html>';
    }

    /** How many pages the PDF has, counted from its page objects. */
    private function pageCount(string $pdf): int
    {
        return preg_match_all('~/Type\s*/Page(?![a-zA-Z])~', $pdf);
    }

    /** @return list<array{float, float, float, float}> every page's MediaBox */
    private function mediaBoxes(string $pdf): array
    {
        // Each page's own box (the page tree holds a copy of the first).
        preg_match_all('~/Type\s*/Page(?![a-zA-Z])\s*/MediaBox\s*\[\s*([-\d.]+)\s+([-\d.]+)\s+([-\d.]+)\s+([-\d.]+)\s*\]~', $pdf, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match): array => [(float) $match[1], (float) $match[2], (float) $match[3], (float) $match[4]], $matches);
    }

    /** The text drawn on the pages, in order, as UTF-8. */
    private function text(string $pdf): string
    {
        $text = '';
        preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $pdf, $streams);

        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);

            if ($content === false || ! str_contains($content, 'BT')) {
                continue;
            }

            preg_match_all('~\[((?:\((?:\\\\.|[^\\\\)])*\)|[^\]])*)\]\s*TJ|\(((?:\\\\.|[^\\\\)])*)\)\s*Tj~s', $content, $shows, PREG_SET_ORDER);

            foreach ($shows as $show) {
                $literals = [];

                if (($show[1] ?? '') !== '') {
                    preg_match_all('~\(((?:\\\\.|[^\\\\)])*)\)~s', $show[1], $parts);
                    $literals = $parts[1];
                } else {
                    $literals = [$show[2] ?? ''];
                }

                foreach ($literals as $literal) {
                    $bytes = $this->unescape($literal);
                    $text .= str_starts_with($bytes, "\xfe\xff") || (strlen($bytes) % 2 === 0 && str_contains($bytes, "\x00"))
                        ? (string) mb_convert_encoding(str_starts_with($bytes, "\xfe\xff") ? substr($bytes, 2) : $bytes, 'UTF-8', 'UTF-16BE')
                        : $bytes;
                }

                $text .= ' ';
            }
        }

        return $text;
    }

    /** A PDF literal string, unescaped. */
    private function unescape(string $literal): string
    {
        return (string) preg_replace_callback('~\\\\([0-7]{1,3}|.)~s', static function (array $match): string {
            $escaped = $match[1];

            if (ctype_digit($escaped)) {
                return chr(octdec($escaped) & 0xFF);
            }

            return match ($escaped) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'b' => "\x08",
                'f' => "\x0c",
                default => $escaped,
            };
        }, $literal);
    }

    /** The work folders renders made and did not delete. @return list<string> */
    private function workFoldersLeft(): array
    {
        return glob(DataDirectory::path('tmp').DIRECTORY_SEPARATOR.PdfRenderer::WORK_PREFIX.'*') ?: [];
    }

    /** dompdf's own files, with their sizes and times, to prove a render writes nothing there. @return array<string, string> */
    private function libraryFiles(): array
    {
        $root = dirname((string) (new \ReflectionClass(Dompdf::class))->getFileName(), 2);
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[$file->getPathname()] = $file->getSize().'@'.$file->getMTime();
        }

        ksort($files);

        return $files;
    }

    // What it makes ----------------------------------------------------------------------------------------

    public function test_it_makes_a_pdf_on_us_letter_portrait_with_the_text_in_it(): void
    {
        $pdf = $this->renderer()->render($this->page('<h1>Statement 1042</h1><p>Zoë Müller paid €12.50 &amp; “thanks”.</p>'), at: $this->at());

        $this->assertStringStartsWith('%PDF-1.', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertSame(1, $this->pageCount($pdf));
        $this->assertSame([[0.0, 0.0, 612.0, 792.0]], $this->mediaBoxes($pdf), 'US Letter portrait is 612 by 792 points');

        $text = $this->text($pdf);
        $this->assertStringContainsString('Statement 1042', $text);
        $this->assertStringContainsString('Zoë Müller paid €12.50 & “thanks”.', $text);

        // The one font, embedded as a subset; the title comes from the document.
        $this->assertMatchesRegularExpression('~/BaseFont\s*/[A-Z]{6}\+DejaVuSans\b~', $pdf);
        $this->assertStringContainsString('/FontFile2', $pdf);
        $this->assertSame(1, preg_match('~/Title\s*\(((?:\\\\.|[^\\\\)])*)\)~', $pdf, $title));
        $this->assertSame("\xfe\xff".mb_convert_encoding('Test document', 'UTF-16BE', 'UTF-8'), $this->unescape($title[1]));
    }

    public function test_the_print_css_it_is_given_makes_two_pages_and_applies_print_rules(): void
    {
        $css = '@media screen { .only-on-screen { display: block; } } @media print { .only-on-screen { display: none; } } .break { page-break-before: always; }';
        $html = $this->page('<p>First page text</p><p class="only-on-screen">Screen only text</p><p class="break">Second page text</p>');

        $pdf = $this->renderer()->render($html, $css, at: $this->at());

        $this->assertSame(2, $this->pageCount($pdf));
        $this->assertSame([[0.0, 0.0, 612.0, 792.0], [0.0, 0.0, 612.0, 792.0]], $this->mediaBoxes($pdf));

        $text = $this->text($pdf);
        $this->assertStringContainsString('First page text', $text);
        $this->assertStringContainsString('Second page text', $text);
        $this->assertStringNotContainsString('Screen only text', $text);
        $this->assertLessThan(strpos($text, 'Second page text'), strpos($text, 'First page text'));

        // Without the CSS it is one page.
        $this->assertSame(1, $this->pageCount($this->renderer()->render($html, at: $this->at())));
    }

    public function test_the_paper_and_orientation_can_be_chosen(): void
    {
        $html = $this->page('<p>Sized</p>');

        $this->assertSame([[0.0, 0.0, 792.0, 612.0]], $this->mediaBoxes($this->renderer()->render($html, paper: 'letter', orientation: 'landscape', at: $this->at())));
        $this->assertSame([[0.0, 0.0, 612.0, 1008.0]], $this->mediaBoxes($this->renderer()->render($html, paper: 'legal', at: $this->at())));

        [$a4] = $this->mediaBoxes($this->renderer()->render($html, paper: 'a4', at: $this->at()));
        $this->assertEqualsWithDelta([0.0, 0.0, 595.28, 841.89], $a4, 0.01);

        $this->assertContains('letter', PdfRenderer::paperSizes());
        $this->assertTrue(PdfRenderer::isAvailable());
    }

    public function test_what_it_cannot_do_is_refused_with_a_clear_message(): void
    {
        foreach ([
            fn () => $this->renderer()->render($this->page('x'), paper: 'napkin'),
            fn () => $this->renderer()->render($this->page('x'), paper: '../../etc'),
            fn () => $this->renderer()->render($this->page('x'), orientation: 'sideways'),
            fn () => $this->renderer()->render(str_repeat('x', PdfRenderer::MAX_INPUT_BYTES + 1)),
            fn () => $this->renderer()->render('', str_repeat('x', PdfRenderer::MAX_INPUT_BYTES + 1)),
        ] as $index => $call) {
            try {
                $call();
                $this->fail("Case {$index} was not refused.");
            } catch (PdfException $exception) {
                $this->assertStringNotContainsString('../../etc', $exception->getMessage());
            }
        }

        $this->assertSame([], $this->workFoldersLeft());
    }

    // The same every time --------------------------------------------------------------------------------

    public function test_the_same_input_and_moment_give_the_same_bytes(): void
    {
        $html = $this->page('<h1>Receipt</h1><p>Paid in full.</p>');
        $css = 'h1 { color: #2b6644; }';

        $first = $this->renderer()->render($html, $css, at: $this->at());
        $second = $this->renderer()->render($html, $css, at: $this->at());

        $this->assertSame(hash('sha256', $first), hash('sha256', $second));
        $this->assertStringContainsString("/CreationDate (D:20261020120000+00'00')", $first);
        $this->assertStringContainsString("/ModDate (D:20261020120000+00'00')", $first);

        // The moment and the input are what differ.
        $this->assertNotSame($first, $this->renderer()->render($html, $css, at: $this->at()->addSecond()));
        $this->assertNotSame($first, $this->renderer()->render($html.' ', $css, at: $this->at()));
    }

    public function test_without_a_moment_it_is_stamped_with_the_time_now_in_utc(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:06:07', 'America/Chicago'));

        try {
            $pdf = $this->renderer()->render($this->page('<p>Now</p>'));
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertStringContainsString("/CreationDate (D:20261201110607+00'00')", $pdf);
    }

    // What it never does -----------------------------------------------------------------------------------

    public function test_nothing_remote_is_fetched_and_no_connection_is_even_made(): void
    {
        // A listener on a free port of this computer: every address in the document points at it, so a
        // fetch by any means (PHP's streams or curl) would at least connect to it.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $this->assertNotFalse($server, $errorMessage);
        $address = 'http://'.stream_socket_get_name($server, false);
        $secure = 'https://'.stream_socket_get_name($server, false);

        // And PHP's own http and https streams are replaced by ones that only write down that they were asked.
        $recorder = new class
        {
            /** @var list<string> */
            public static array $opened = [];

            public mixed $context = null;

            public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
            {
                self::$opened[] = $path;

                return false;
            }

            /** @return array<int|string, int>|false */
            public function url_stat(string $path, int $flags): array|false
            {
                self::$opened[] = $path;

                return false;
            }
        };

        $html = $this->page(
            '<h1 class="remote">Remote test</h1>'
            .'<img src="'.$address.'/logo.png" alt="logo" width="40" height="40">'
            .'<img src="'.$secure.'/logo.png" alt="logo" width="40" height="40">'
            .'<div style="background-image: url('.$address.'/background.png)">Background</div>'
            .'<p class="font">With a font</p>'
            .'<object data="'.$address.'/object.pdf"></object><iframe src="'.$address.'/frame.html"></iframe>',
            '<link rel="stylesheet" href="'.$address.'/linked.css">'
            .'<base href="'.$address.'/">'
            .'<style>@import url('.$address.'/imported.css); @import "'.$secure.'/imported.css";'
            .' @font-face { font-family: "Fetched"; src: url('.$address.'/font.ttf) format("truetype"); }'
            .' .font { font-family: "Fetched"; } .remote:after { content: url('.$address.'/after.png); }</style>'
            .'<img src="relative.png" alt="relative">',
        );
        $css = '@import url('.$address.'/print.css); body { background: url('.$secure.'/paper.png); }';

        stream_wrapper_unregister('http');
        stream_wrapper_unregister('https');
        stream_wrapper_register('http', $recorder::class);
        stream_wrapper_register('https', $recorder::class);

        try {
            $pdf = $this->renderer()->render($html, $css, at: $this->at());
        } finally {
            stream_wrapper_restore('http');
            stream_wrapper_restore('https');
        }

        stream_set_blocking($server, false);
        $connection = @stream_socket_accept($server, 0);
        fclose($server);

        $this->assertFalse($connection, 'something connected to the address in the document');
        $this->assertSame([], $recorder::$opened, 'an http or https address was opened');
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('Remote test', $this->text($pdf));
        $this->assertSame([], $this->workFoldersLeft());
    }

    public function test_no_local_file_is_read_by_any_kind_of_address(): void
    {
        $folder = DataDirectory::path('private-for-the-test');
        @mkdir($folder, 0700, true);
        file_put_contents($folder.DIRECTORY_SEPARATOR.'leak.css', '.leak:after { content: "LEAKED FROM A FILE"; }');
        $url = 'file:///'.ltrim(str_replace('\\', '/', $folder), '/').'/leak.css';
        $plain = str_replace('\\', '/', $folder).'/leak.css';

        foreach ([
            $this->page('<p class="leak">Marker</p>', '<link rel="stylesheet" href="'.$url.'">'),
            $this->page('<p class="leak">Marker</p>', '<link rel="stylesheet" href="'.$plain.'">'),
            $this->page('<p class="leak">Marker</p>', '<style>@import url("'.$url.'");</style>'),
            $this->page('<p class="leak">Marker</p>', '<style>@import url("'.$plain.'");</style>'),
            $this->page('<p class="leak">Marker</p>', '<link rel="stylesheet" href="phar://'.$plain.'/x.css">'),
        ] as $index => $html) {
            $text = $this->text($this->renderer()->render($html, '@import url("'.$url.'");', at: $this->at()));

            $this->assertStringContainsString('Marker', $text, "case {$index}");
            $this->assertStringNotContainsString('LEAKED', $text, "case {$index}");
        }
    }

    public function test_a_data_uri_is_the_one_address_that_works(): void
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);

        $with = $this->renderer()->render($this->page('<img src="data:image/png;base64,'.base64_encode($png).'" width="20" height="20" alt="logo">'), at: $this->at());

        $this->assertMatchesRegularExpression('~/Subtype\s*/Image~', $with);
    }

    public function test_no_script_runs_neither_php_nor_javascript(): void
    {
        $marker = DataDirectory::path('script-ran.txt');
        $html = $this->page(
            '<p>Script test</p>'
            .'<script type="text/php">file_put_contents('.var_export($marker, true).', "ran"); $pdf->text(10, 10, "PHP RAN", null, 12);</script>'
            .'<script type="text/javascript">app.alert("JavaScript ran");</script>'
            .'<script>this.print();</script>'
        );

        $pdf = $this->renderer()->render($html, at: $this->at());

        $this->assertFileDoesNotExist($marker);
        $text = $this->text($pdf);
        $this->assertStringContainsString('Script test', $text);
        $this->assertStringNotContainsString('PHP RAN', $text);
        $this->assertStringNotContainsString('/JavaScript', $pdf);
        $this->assertStringNotContainsString('/JS', $pdf);
        $this->assertStringNotContainsString('/OpenAction', $pdf);
        $this->assertStringNotContainsString('app.alert', $pdf);
        $this->assertStringNotContainsString('this.print', $pdf);

        $options = PdfRenderer::options(DataDirectory::path('tmp'));
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertFalse($options->getIsJavascriptEnabled());
        $this->assertFalse($options->getIsRemoteEnabled());
        $this->assertSame(['data://'], array_keys($options->getAllowedProtocols()));
    }

    public function test_it_writes_nothing_next_to_the_library_and_leaves_no_working_files(): void
    {
        $before = $this->libraryFiles();
        $font = base64_encode((string) file_get_contents(dirname((string) (new \ReflectionClass(Dompdf::class))->getFileName(), 2).'/lib/fonts/DejaVuSans-Bold.ttf'));

        // A document that brings its own font (from a data: URI) and an image: both make working files.
        $pdf = $this->renderer()->render($this->page(
            '<p class="own">Own font</p><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==" alt="dot">',
            '<style>@font-face { font-family: "Brought"; src: url(data:font/ttf;base64,'.$font.') format("truetype"); } .own { font-family: "Brought"; }</style>',
        ), at: $this->at());

        $this->assertStringContainsString('Own font', $this->text($pdf));
        $this->assertMatchesRegularExpression('~/BaseFont\s*/[A-Z]{6}\+DejaVuSans-Bold~', $pdf, 'the font the document brought was used');
        $this->assertSame($before, $this->libraryFiles(), 'a render changed or added a file in the library\'s folder');
        $this->assertSame([], $this->workFoldersLeft());

        // A font one render brought is not there for the next.
        $next = $this->renderer()->render($this->page('<p style="font-family: Brought">Next</p>'), at: $this->at());
        $this->assertDoesNotMatchRegularExpression('~/BaseFont\s*/[A-Z]{6}\+[^\s/]*Brought~i', $next);
    }

    public function test_a_work_folder_can_be_named_and_is_left_empty(): void
    {
        $folder = DataDirectory::path('pdf-work');
        $renderer = new PdfRenderer($folder);

        $this->assertStringStartsWith('%PDF-', $renderer->render($this->page('<p>Named folder</p>'), at: $this->at()));
        $this->assertDirectoryExists($folder);
        $this->assertSame([], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));
    }

    public function test_the_error_handler_is_put_back_after_a_render_and_warnings_outside_it_still_count(): void
    {
        $handler = static fn (): bool => false;
        set_error_handler($handler);

        try {
            $this->renderer()->render($this->page('<p style="background: url(http://127.0.0.1:9/x.png)">Warned</p>'), at: $this->at());
            $this->renderer()->render($this->page('<p>x</p>'), paper: 'napkin');
        } catch (PdfException) {
            // The refusal happens before any handler is set; the handler must be the test's still.
        } finally {
            $current = set_error_handler(static fn (): bool => false);
            restore_error_handler();
            restore_error_handler();
        }

        $this->assertSame($handler, $current);
    }

    public function test_a_work_folder_that_cannot_be_made_is_a_clear_error(): void
    {
        // A file where the folder should be.
        $blocked = DataDirectory::path('not-a-folder');
        file_put_contents($blocked, 'a file');

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('could not be made. Check that this site may write to its data folder.');

        (new PdfRenderer($blocked))->render($this->page('<p>Private words 7731</p>'), at: $this->at());
    }
}
