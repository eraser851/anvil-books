<?php

namespace App\Bills;

use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;

/**
 * One payment of bills, read whole on a day, for its page (the bills plan's
 * sections C to E and G): the payment with its vendor, account and entry; what
 * it was put on or taken off by then, its own form's bills and what its rest
 * was used on later; what the vendor paid back of the rest; its amounts; its
 * void; what it was copied from and what was copied from it; what the bank has
 * of it; and what can be done with it.
 *
 * A payment dated after the day is read on its own date.
 *
 * What can be done is asked as BillReading asks it, on the same day: each is
 * allowed, or has the refusals of the service that does it. Nothing is written
 * and nothing is locked to find out.
 *  - use_credit and refund_credit, of what is left (SettlementReading);
 *  - void, which is asked for "Void and copy" too;
 *  - take_off, on each thing of it that stands on a bill.
 *
 * @phpstan-import-type Action from SettlementReading
 * @phpstan-import-type AtTheBank from SettlementReading
 * @phpstan-import-type Figures from SettlementReading
 * @phpstan-import-type Refunded from SettlementReading
 * @phpstan-import-type Settled from SettlementReading
 */
final class BillPaymentReading
{
    public function __construct(private readonly SettlementReading $reading, private readonly BillVoids $voids) {}

    /**
     * @return array{
     *     document: BillPayment, on: string, words: string, figures: Figures, entry: LedgerEntry|null, settled: list<Settled>, refunds: list<Refunded>,
     *     void: array{date: string, reason: string, entry: LedgerEntry, row: DocumentVoid}|null,
     *     copied_from: BillPayment|null, copies: list<BillPayment>, bank: AtTheBank,
     *     actions: array{use_credit: Action, refund_credit: Action, void: Action},
     * } words: "check 1210"
     */
    public function on(BillPayment|int $payment, string $date): array
    {
        $payment = BillPayment::query()->with(['contact', 'account', 'entry', 'copiedFrom'])->findOrFail($payment instanceof BillPayment ? $payment->id : $payment);
        $on = max(Dates::require($date), Dates::plain((string) $payment->payment_date));
        $settled = $this->reading->settled($payment, $on);
        $refunds = $this->reading->refunds($payment, $on);
        $void = SettlementReading::voidOf($payment);

        return [
            'document' => $payment,
            'on' => $on,
            'words' => mb_substr(SettlementForms::methodAndReference($payment->method, $payment->reference), 2),
            'figures' => $this->reading->figures($payment, $on, $settled, $refunds),
            'entry' => $payment->entry,
            'settled' => $settled,
            'refunds' => $refunds,
            'void' => $void,
            'copied_from' => $payment->copiedFrom,
            'copies' => array_values(BillPayment::query()->where('copied_from_bill_payment_id', $payment->id)->orderBy('id')->get()->all()),
            'bank' => $this->reading->atTheBank($payment->entry_id, $void['row'] ?? null),
            'actions' => [
                'use_credit' => $this->reading->useCredit($payment, $on),
                'refund_credit' => $this->reading->refundCredit($payment, $on),
                'void' => SettlementReading::action($this->voids->refusalsOn($payment, $on)),
            ],
        ];
    }
}
