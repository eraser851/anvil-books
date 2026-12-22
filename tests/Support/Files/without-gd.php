<?php

/*
 * Run by Tests\Unit\CleanImageWithoutGdTest in a PHP started with no php.ini (-n), so
 * that no shared extension (gd among them) is loaded. It loads the shared
 * file classes by hand, with no autoloader and nothing from Laravel, and
 * prints as JSON what they do without gd: every picture refused with its
 * reason, a PDF still taken.
 */

$folder = dirname(__DIR__, 3).'/packages/platform/src/Files/';

require $folder.'FileRefusedException.php';
require $folder.'FileKind.php';
require $folder.'CleanImage.php';

use Anvil\Platform\Files\CleanImage;
use Anvil\Platform\Files\FileKind;
use Anvil\Platform\Files\FileRefusedException;

$result = [
    'gd' => extension_loaded('gd'),
    'available' => CleanImage::isAvailable(),
    'refusals' => [],
];

// The refusal comes before a byte of the file is read, so no picture is needed here.
foreach (FileKind::IMAGES as $kind) {
    try {
        CleanImage::reencode('not read', $kind);
        $result['refusals'][] = null;
    } catch (FileRefusedException $refusal) {
        $result['refusals'][] = [$refusal->reason, $refusal->details];
    }
}

$result['pdf'] = FileKind::check('%PDF-1.4'."\n", 'scan.pdf');

echo json_encode($result);
