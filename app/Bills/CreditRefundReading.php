<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorCredit;
use App\Models\VendorCreditDraw;
use App\Models\VendorCreditRefund;

/**
 * One refund of a vendor's credit, read whole on a day, for its page (the
 * bills plan's sections E and G): the refund with its vendor, account and
 * entry; which credits, and which payments' rests, it paid back; its void;
 * what the bank has of it; and whether it can be voided that day, or the
 * refusals of the void. It is never copied, so it has no "Void and copy".
 *
 * A refund dated after the day is read on its own date. Nothing is written and
 * nothing is locked.
 *
 * @phpstan-import-type Action from SettlementReading
 * @phpstan-import-type AtTheBank from SettlementReading
 */
final class CreditRefundReading
{
    public function __construct(private readonly SettlementReading $reading, private readonly BillVoids $voids) {}

    /**
     * @return array{
     *     document: VendorCreditRefund, on: string, words: string, entry: LedgerEntry|null,
     *     draws: list<array{from_type: string, from_id: int, document: BillPayment|VendorCredit, label: string, date: string, amount: Money}>,
     *     void: array{date: string, reason: string, entry: LedgerEntry, row: DocumentVoid}|null, bank: AtTheBank,
     *     actions: array{void: Action},
     * } words: "bank transfer"; draws in the form's order, each with the date of the credit or the payment it is from
     */
    public function on(VendorCreditRefund|int $refund, string $date): array
    {
        $refund = VendorCreditRefund::query()->with(['contact', 'account', 'entry', 'draws'])->findOrFail($refund instanceof VendorCreditRefund ? $refund->id : $refund);
        $on = max(Dates::require($date), Dates::plain((string) $refund->refund_date));
        $draws = array_values($refund->draws->all());
        $sources = BillSettlementForms::sources(array_map(static fn (VendorCreditDraw $draw): array => ['line' => 1, 'vendor_bill_id' => null, 'from_type' => $draw->from_type, 'from_id' => $draw->from_id, 'amount_minor' => $draw->amount_minor], $draws));
        $void = SettlementReading::voidOf($refund);

        return [
            'document' => $refund,
            'on' => $on,
            'words' => mb_substr(SettlementForms::methodAndReference($refund->method, $refund->reference), 2),
            'entry' => $refund->entry,
            'draws' => array_map(static function (VendorCreditDraw $draw) use ($sources): array {
                $source = $sources["{$draw->from_type} {$draw->from_id}"];

                return ['from_type' => $draw->from_type, 'from_id' => $draw->from_id, 'document' => $source, 'label' => $source->label(), 'date' => BillSettlements::dateOf($source), 'amount' => $draw->amount()];
            }, $draws),
            'void' => $void,
            'bank' => $this->reading->atTheBank($refund->entry_id, $void['row'] ?? null),
            'actions' => ['void' => SettlementReading::action($this->voids->refusalsOn($refund, $on))],
        ];
    }
}
