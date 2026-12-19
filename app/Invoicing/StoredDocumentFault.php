<?php

namespace App\Invoicing;

use RuntimeException;

/**
 * An issued document's stored PDF is missing from the "documents" store, or
 * its bytes no longer have the SHA-256 the document keeps (a bad restore, a
 * hand edit). The PDF is never made again: the page names the problem and the
 * check, `php artisan anvil:documents:check`.
 */
final class StoredDocumentFault extends RuntimeException
{
    public const MISSING = 'pdf_missing';

    public const CHANGED = 'pdf_changed';

    public function __construct(public readonly string $fault, public readonly string $document)
    {
        parent::__construct($fault === self::MISSING
            ? "The stored PDF of {$document} is missing. It is never made again; restore it from a backup. php artisan anvil:documents:check checks every stored PDF."
            : "The stored PDF of {$document} has changed since it was issued. It is never made again; restore it from a backup. php artisan anvil:documents:check checks every stored PDF.");
    }
}
