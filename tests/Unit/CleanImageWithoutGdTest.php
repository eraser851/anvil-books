<?php

namespace Tests\Unit;

use Anvil\Platform\Files\FileKind;
use Anvil\Platform\Files\FileRefusedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The picture cleaner on a PHP without the gd extension (Books 0.8; plan
 * X13): every picture is refused with a reason an application can word, and
 * a PDF, which needs no drawing, is still taken.
 *
 * gd can't be taken out of the PHP the tests run in, so the question is put
 * to a second PHP started with no php.ini, which loads no extension that is
 * a file of its own: tests/Support/Files/without-gd.php answers it.
 */
class CleanImageWithoutGdTest extends TestCase
{
    public function test_without_gd_every_picture_is_refused_and_a_pdf_is_still_taken(): void
    {
        $script = dirname(__DIR__).DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'Files'.DIRECTORY_SEPARATOR.'without-gd.php';

        $php = new Process([PHP_BINARY, '-n', $script]);
        $php->setTimeout(60);
        $php->run();

        $this->assertSame(0, $php->getExitCode(), $php->getErrorOutput().$php->getOutput());

        $answer = json_decode($php->getOutput(), true);
        $this->assertIsArray($answer, $php->getOutput());

        if ($answer['gd'] === true) {
            $this->markTestSkipped('This PHP has gd built in, so it can\'t be started without it.');
        }

        $this->assertFalse($answer['available']);
        $this->assertSame([
            [FileRefusedException::NO_IMAGE_SUPPORT, ['kind' => FileKind::JPEG]],
            [FileRefusedException::NO_IMAGE_SUPPORT, ['kind' => FileKind::PNG]],
            [FileRefusedException::NO_IMAGE_SUPPORT, ['kind' => FileKind::WEBP]],
        ], $answer['refusals']);
        $this->assertSame(FileKind::PDF, $answer['pdf']);
    }
}
