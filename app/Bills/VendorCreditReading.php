<?php

namespace App\Bills;

use App\Ledger\Dates;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditLine;

/**
 * One vendor's credit, read whole on a day, for its page (the bills plan's
 * sections D, E and G): the credit with its vendor, lines and entry, neither
 * of them when it was carried in; the bill it is for; what it was put on or
 * taken off by then, what the vendor paid back of it, and its amounts; its
 * void; what it was copied from and what was copied from it; its files; and
 * what can be done with it.
 *
 * A credit dated after the day is read on its own date. One carried in, which
 * is from before the payables start date, is read on any day from its own.
 *
 * What can be done is asked as BillReading asks it, on the same day: each is
 * allowed, or has the refusals of the service that does it. Nothing is written
 * and nothing is locked to find out.
 *  - use_credit and refund_credit, of what is left (SettlementReading);
 *  - void, which is asked for "Void and copy" too; one carried in is never void;
 *  - take_off, on each thing of it that stands on a bill.
 *
 * @phpstan-import-type Action from SettlementReading
 * @phpstan-import-type Figures from SettlementReading
 * @phpstan-import-type Refunded from SettlementReading
 * @phpstan-import-type Settled from SettlementReading
 */
final class VendorCreditReading
{
    public function __construct(private readonly SettlementReading $reading, private readonly BillVoids $voids) {}

    /**
     * @return array{
     *     document: VendorCredit, on: string, figures: Figures, lines: list<VendorCreditLine>, entry: LedgerEntry|null, bill: VendorBill|null, settled: list<Settled>, refunds: list<Refunded>,
     *     void: array{date: string, reason: string, entry: LedgerEntry, row: DocumentVoid}|null,
     *     copied_from: VendorCredit|null, copies: list<VendorCredit>,
     *     receipts: list<Receipt>, receipts_taken_off: list<Receipt>,
     *     actions: array{use_credit: Action, refund_credit: Action, void: Action},
     * }
     */
    public function on(VendorCredit|int $credit, string $date): array
    {
        $credit = VendorCredit::query()->with(['contact', 'lines.account', 'entry', 'bill', 'copiedFrom'])->findOrFail($credit instanceof VendorCredit ? $credit->id : $credit);
        $on = max(Dates::require($date), Dates::plain((string) $credit->credit_date));
        [$takenOff, $receipts] = Receipt::query()->with('removal')->where('document_type', VendorCredit::DOCUMENT_TYPE)->where('document_id', $credit->id)->orderBy('id')->get()
            ->partition(static fn (Receipt $receipt): bool => $receipt->removal !== null);
        $settled = $this->reading->settled($credit, $on);
        $refunds = $this->reading->refunds($credit, $on);

        return [
            'document' => $credit,
            'on' => $on,
            'figures' => $this->reading->figures($credit, $on, $settled, $refunds),
            'lines' => array_values($credit->lines->all()),
            'entry' => $credit->entry,
            'bill' => $credit->bill,
            'settled' => $settled,
            'refunds' => $refunds,
            'void' => SettlementReading::voidOf($credit),
            'copied_from' => $credit->copiedFrom,
            'copies' => array_values(VendorCredit::query()->where('copied_from_vendor_credit_id', $credit->id)->orderBy('id')->get()->all()),
            'receipts' => array_values($receipts->all()),
            'receipts_taken_off' => array_values($takenOff->all()),
            'actions' => [
                'use_credit' => $this->reading->useCredit($credit, $on),
                'refund_credit' => $this->reading->refundCredit($credit, $on),
                'void' => SettlementReading::action($this->voids->refusalsOn($credit, $on)),
            ],
        ];
    }
}
