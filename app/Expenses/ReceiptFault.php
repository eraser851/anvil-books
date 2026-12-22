<?php

namespace App\Expenses;

use RuntimeException;

/**
 * A receipt's stored file is missing from the "receipts" store, or its bytes no
 * longer have the SHA-256 the receipt keeps (a bad restore, a hand edit). The
 * file is never replaced: the page names the problem and the check,
 * `php artisan anvil:documents:check`.
 */
final class ReceiptFault extends RuntimeException
{
    public const MISSING = 'receipt_missing';

    public const CHANGED = 'receipt_changed';

    public function __construct(public readonly string $fault, public readonly string $name)
    {
        parent::__construct(($fault === self::MISSING
            ? "The stored file of the receipt {$name} is missing."
            : "The stored file of the receipt {$name} has changed since it was added.")
            .' Restore it from a backup. php artisan anvil:documents:check checks every stored file.');
    }
}
