<?php

namespace App\Expenses;

/** A file that may be kept as a receipt, checked by ReceiptFiles: its name, what it is, and the bytes to store (a picture's are drawn again). */
final readonly class ReceiptFile
{
    public string $sha256;

    /** @param string $mediaType one of Anvil\Platform\Files\FileKind::ALL */
    public function __construct(
        public string $name,
        public string $mediaType,
        public string $bytes,
    ) {
        $this->sha256 = hash('sha256', $bytes);
    }
}
