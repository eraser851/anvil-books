<?php

namespace App\Invoicing;

use Anvil\Platform\Files\FileStore;
use App\Models\CreditNote;
use App\Models\Estimate;
use App\Models\Invoice;

/**
 * Reads an issued document's stored PDF as it was stored (the invoicing
 * plan's section H, "Served as stored"): the bytes in the "documents" store
 * named by the SHA-256 the document keeps, checked against it first. A
 * missing or changed file is reported (StoredDocumentFault), never made again.
 */
final class StoredDocuments
{
    /**
     * An issued invoice's PDF.
     *
     * @throws StoredDocumentFault
     */
    public function invoicePdf(Invoice $invoice): string
    {
        return $this->read($invoice->pdf_sha256, $invoice->number);
    }

    /**
     * An issued credit note's PDF.
     *
     * @throws StoredDocumentFault
     */
    public function creditNotePdf(CreditNote $creditNote): string
    {
        return $this->read($creditNote->pdf_sha256, $creditNote->number);
    }

    /**
     * An issued estimate's PDF.
     *
     * @throws StoredDocumentFault
     */
    public function estimatePdf(Estimate $estimate): string
    {
        return $this->read($estimate->pdf_sha256, $estimate->number);
    }

    /**
     * The bytes stored under a document's kept SHA-256.
     *
     * @throws StoredDocumentFault
     */
    public function read(?string $hash, string $document): string
    {
        $fault = self::fault($hash);

        if ($fault !== null) {
            throw new StoredDocumentFault($fault, $document);
        }

        $bytes = DocumentStore::store()->read((string) $hash);

        // Checked once more on the bytes read, in case the file changed between the check and the read.
        if ($bytes === null) {
            throw new StoredDocumentFault(StoredDocumentFault::MISSING, $document);
        }

        if (! hash_equals((string) $hash, hash('sha256', $bytes))) {
            throw new StoredDocumentFault(StoredDocumentFault::CHANGED, $document);
        }

        return $bytes;
    }

    /** What is wrong with the file a document keeps the SHA-256 of, or null when it is there and matches. */
    public static function fault(?string $hash): ?string
    {
        $store = DocumentStore::store();

        if ($hash === null || ! FileStore::isHash($hash) || ! $store->has($hash)) {
            return StoredDocumentFault::MISSING;
        }

        return $store->matches($hash) ? null : StoredDocumentFault::CHANGED;
    }

    /** Whether a stored file that is there can be read to its end: one that can't is not known to have changed. */
    public static function readable(FileStore $store, string $hash): bool
    {
        return @hash_file('sha256', $store->path($hash)) !== false;
    }
}
