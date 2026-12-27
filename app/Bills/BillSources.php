<?php

namespace App\Bills;

use App\Ledger\EntrySources;
use App\Models\VendorBill;

/**
 * The bills' source type in the ledger's registry of entry sources
 * (App\Ledger\EntrySources), so the journal and an entry's page say "Bill 14"
 * and "Void of Bill 14". A bill has no page yet, so nothing links to one.
 *
 * A bill's entry is reversed only by the bill's own void, made by BillVoids:
 * the ledger refuses every other reversal of it.
 */
final class BillSources
{
    public static function register(EntrySources $sources): void
    {
        $bills = static fn (array $ids): array => VendorBill::query()->whereIn('id', $ids)->orderBy('id')->get(['id'])
            ->mapWithKeys(static fn (VendorBill $bill): array => [$bill->id => ['before' => '', 'name' => $bill->label()]])->all();

        $sources->register(Bills::SOURCE_TYPE, $bills, null, 'bill', 'by a void', 'Void of', static fn (int $entryId): bool => BillVoids::isVoiding($entryId));
    }
}
