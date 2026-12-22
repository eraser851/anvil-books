<?php

namespace App\Expenses;

use Anvil\Platform\Files\FileKind;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** A receipt's checked bytes, with what a response that sends them says of them: the stored type and a safe file name. */
final readonly class ReceiptContents
{
    /** The name with nothing in it a computer's file names can't hold. */
    public string $fileName;

    public function __construct(
        public string $bytes,
        public string $mediaType,
        string $name,
    ) {
        $safe = trim((string) preg_replace('~[\p{C}/\\\\<>:"|?*%]+~u', '-', mb_scrub($name, 'UTF-8')), ' .');
        $this->fileName = $safe === '' ? 'receipt.'.FileKind::extension($mediaType) : $safe;
    }

    /** The Content-Disposition header: shown in the browser, or saved. A name in other letters is sent both ways browsers read it. */
    public function disposition(bool $download): string
    {
        $plain = (string) preg_replace('/[^\x20-\x7E]+/', '-', Str::ascii($this->fileName));

        return HeaderUtils::makeDisposition($download ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE, $this->fileName, str_replace(['/', '\\', '%'], '-', $plain));
    }
}
