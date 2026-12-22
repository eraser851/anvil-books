<?php

namespace App\Expenses;

use Anvil\Platform\Files\FileStore;
use App\Models\Receipt;

/**
 * Reads a receipt as it was stored, for View and Download (the expenses plan's
 * section H): the bytes in the "receipts" store named by the SHA-256 the
 * receipt keeps, checked against it first. A missing or changed file is
 * reported (ReceiptFault), never replaced. A receipt that was taken off its
 * document can still be read.
 */
final class StoredReceipts
{
    /** @throws ReceiptFault */
    public function read(Receipt $receipt): ReceiptContents
    {
        $fault = self::fault($receipt->sha256);

        if ($fault !== null) {
            throw new ReceiptFault($fault, $receipt->name);
        }

        $bytes = ReceiptStore::store()->read($receipt->sha256);

        // Checked once more on the bytes read, in case the file changed between the check and the read.
        if ($bytes === null) {
            throw new ReceiptFault(ReceiptFault::MISSING, $receipt->name);
        }

        if (! hash_equals($receipt->sha256, hash('sha256', $bytes))) {
            throw new ReceiptFault(ReceiptFault::CHANGED, $receipt->name);
        }

        return new ReceiptContents($bytes, $receipt->media_type, $receipt->name);
    }

    /** What is wrong with the file under this SHA-256, or null when it is there and matches. */
    public static function fault(string $hash): ?string
    {
        $store = ReceiptStore::store();

        return match (true) {
            ! FileStore::isHash($hash), ! $store->has($hash) => ReceiptFault::MISSING,
            ! $store->matches($hash) => ReceiptFault::CHANGED,
            default => null,
        };
    }
}
