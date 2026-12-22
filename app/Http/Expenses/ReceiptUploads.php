<?php

namespace App\Http\Expenses;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * The files chosen in a form, read for App\Expenses\Receipts: each one's name
 * as the browser gave it and its bytes, and nothing it says of its own kind.
 * What a file may be is the service's to say; here is only a file that did not
 * arrive, or arrived in part.
 */
final class ReceiptUploads
{
    /**
     * @param  string  $name  the field's name: one file ("file") or several ("receipts")
     * @return array{0: list<array{name: string, bytes: string}>, 1: list<string>} the files, and a sentence for each that did not arrive
     */
    public static function read(Request $request, string $name): array
    {
        $given = $request->file($name);
        [$files, $failed] = [[], []];

        foreach (is_array($given) ? $given : [$given] as $file) {
            if (! $file instanceof UploadedFile || $file->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $bytes = $file->isValid() ? @file_get_contents($file->getPathname()) : false;

            if ($bytes === false) {
                $failed[] = self::whyNot($file);
            } else {
                $files[] = ['name' => $file->getClientOriginalName(), 'bytes' => $bytes];
            }
        }

        return [$files, $failed];
    }

    private static function whyNot(UploadedFile $file): string
    {
        $name = trim($file->getClientOriginalName()) === '' ? 'The file' : trim($file->getClientOriginalName());

        return in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? "{$name} is larger than this server takes ({$file->getMaxFilesize()} bytes; PHP's upload_max_filesize). Choose a smaller file, or raise that limit on the server."
            : "{$name} did not arrive whole. Choose it again.";
    }
}
