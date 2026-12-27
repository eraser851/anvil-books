<?php

namespace App\Bills;

use App\Ledger\EntrySources;
use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;

/**
 * The bills' source types in the ledger's registry of entry sources
 * (App\Ledger\EntrySources), so the journal and an entry's page say "Bill 14"
 * and "Void of Bill payment 6": a bill, a payment of bills, a vendor's credit
 * and a refund of one. Each links to its own page.
 *
 * The entry of each is reversed only by the document's own void, made by
 * BillVoids: the ledger refuses every other reversal of it.
 */
final class BillSources
{
    /** Each document => the word an entry's page has for it. */
    private const DOCUMENTS = [VendorBill::class => 'bill', BillPayment::class => 'bill payment', VendorCredit::class => 'vendor credit', VendorCreditRefund::class => 'credit refund'];

    /** The route of each document's own page. */
    public const PAGES = [VendorBill::class => 'expenses.bills.show', BillPayment::class => 'expenses.bills.payments.show', VendorCredit::class => 'expenses.bills.credits.show', VendorCreditRefund::class => 'expenses.bills.refunds.show'];

    public static function register(EntrySources $sources): void
    {
        foreach (self::DOCUMENTS as $model => $word) {
            $names = static fn (array $ids): array => $model::query()->whereIn('id', $ids)->orderBy('id')->get(['id'])
                ->mapWithKeys(static fn (VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): array => [$document->id => ['before' => '', 'name' => $document->label()]])->all();

            $sources->register($model::DOCUMENT_TYPE, $names, self::PAGES[$model], $word, 'by a void', 'Void of', static fn (int $entryId): bool => BillVoids::isVoiding($entryId));
        }
    }
}
