<?php

namespace App\Expenses;

use App\Invoicing\StoredDocuments;
use App\Ledger\FaultPlace;
use App\Ledger\LedgerFault;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Models\VendorCredit;

/**
 * The receipts' part of `php artisan anvil:documents:check` (the expenses
 * plan's section H): every receipt, one taken off its document included, has
 * its file in the "receipts" store with the SHA-256 it keeps. unused() lists
 * the stored files no receipt names. It only reads: a missing or changed file
 * is named, never replaced, and an unused one is never deleted.
 */
final class ReceiptsCheck
{
    private int $count = 0;

    /** @return list<LedgerFault> every fault found, in the order the receipts were added */
    public function run(): array
    {
        $faults = [];
        $this->count = 0;

        foreach (Receipt::query()->orderBy('id')->lazyById() as $receipt) {
            $this->count++;
            $fault = StoredReceipts::fault($receipt->sha256);

            if ($fault !== null) {
                $document = match ($receipt->document_type) {
                    Expense::DOCUMENT_TYPE => Expense::query()->find($receipt->document_id),
                    Transfer::DOCUMENT_TYPE => Transfer::query()->find($receipt->document_id),
                    VendorBill::DOCUMENT_TYPE => VendorBill::query()->find($receipt->document_id),
                    VendorCredit::DOCUMENT_TYPE => VendorCredit::query()->find($receipt->document_id),
                    default => null,
                };
                $what = "Receipt {$receipt->id}, {$receipt->name}, of ".($document?->label() ?? "{$receipt->document_type} {$receipt->document_id}");

                $about = new FaultPlace($receipt->document_type, $receipt->document_id, $document?->label(), file: $receipt->name, unreadable: $fault === ReceiptFault::CHANGED && ! StoredDocuments::readable(ReceiptStore::store(), $receipt->sha256));

                $faults[] = $fault === ReceiptFault::MISSING
                    ? new LedgerFault(ReceiptFault::MISSING, "{$what}: its stored file is missing from the receipts store.", $about)
                    : new LedgerFault(ReceiptFault::CHANGED, "{$what}: its stored file no longer matches the SHA-256 the receipt keeps.", $about);
            }
        }

        return $faults;
    }

    /** How many receipts the last run checked. */
    public function count(): int
    {
        return $this->count;
    }

    /** @return list<string> the SHA-256 of each file in the store that no receipt names */
    public function unused(): array
    {
        // The files first: one being added now has its row soon after its file.
        $stored = ReceiptStore::store()->hashes();

        return array_values(array_diff($stored, Receipt::query()->distinct()->pluck('sha256')->all()));
    }
}
