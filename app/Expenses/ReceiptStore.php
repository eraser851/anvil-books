<?php

namespace App\Expenses;

use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use LogicException;

/**
 * Where receipts live (the expenses plan's section H): the "receipts" store
 * of the shared file store, registered in config/anvil.php, each file named
 * by its SHA-256, which the receipt's row keeps. It travels in every export
 * and backup with the store. The files are not encrypted in the data folder,
 * as issued invoices' PDFs are not. Receipts writes to it and StoredReceipts reads it.
 */
final class ReceiptStore
{
    public const NAME = 'receipts';

    /** The store. A Books whose configuration does not register it is a mistake in the product. */
    public static function store(): FileStore
    {
        return FileStores::find(self::NAME) ?? throw new LogicException('The "receipts" file store is not registered in config/anvil.php (transfer.file_stores).');
    }
}
