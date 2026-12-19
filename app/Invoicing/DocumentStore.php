<?php

namespace App\Invoicing;

use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use LogicException;

/**
 * Where issued documents' PDFs live (the invoicing plan's section H): the
 * "documents" store of the shared file store, registered in config/anvil.php,
 * each file named by its SHA-256, which the issued invoice or credit note
 * keeps. A PDF is stored once, at issue, and never made again; it travels in
 * every export and backup with the store. Download and Print read the stored
 * bytes and check them against the kept SHA-256 (FileStore::matches) first.
 */
final class DocumentStore
{
    public const NAME = 'documents';

    /** The store. A Books whose configuration does not register it is a mistake in the product. */
    public static function store(): FileStore
    {
        return FileStores::find(self::NAME) ?? throw new LogicException('The "documents" file store is not registered in config/anvil.php (transfer.file_stores).');
    }
}
