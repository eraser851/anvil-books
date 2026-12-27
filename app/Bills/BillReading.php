<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Models\VendorCredit;

/**
 * One bill, read whole on a day, for its page (the bills plan's sections A to
 * D and G): the bill with its vendor, lines and entry; its figures and status
 * (Payables); everything that was put on it or taken off again by then; the
 * credits for it; its void; what it was copied from and what was copied from
 * it; its receipts; and what can be done with it.
 *
 * A bill dated after the day is read on its own date.
 *
 * What can be done is asked of the services that do it, on the same day,
 * whatever their forms still ask for: each is allowed, or has their refusals,
 * sentences and all. Nothing is written and nothing is locked to find out.
 *  - record_payment: a cent is tried on the bill; one owed nothing says so;
 *  - record_credit: a paid bill may still be credited (what is over is then
 *    left with the vendor), as long as its credits come to less than it;
 *  - void, which is asked for "Void and copy" too;
 *  - take_off, on each thing that stands on the bill.
 */
final class BillReading
{
    public function __construct(
        private readonly Payables $payables,
        private readonly BillSettlements $settlements,
        private readonly BillSettlementForms $forms,
        private readonly BillVoids $voids,
        private readonly CreditUses $uses,
    ) {}

    /**
     * @return array{
     *     document: VendorBill, on: string, figures: array<string, mixed>, lines: list<VendorBillLine>, entry: LedgerEntry|null,
     *     settled: list<array{application_id: int, date: string, from_type: string, from_id: int, label: string, words: string, amount: Money, reason: string|null, stands: bool, take_off: array{allowed: bool, refusals: list<Refusal>}|null}>,
     *     credits: list<array{document: VendorCredit, date: string, amount: Money, void_date: string|null}>,
     *     void: array{date: string, reason: string, entry: LedgerEntry, row: DocumentVoid}|null,
     *     copied_from: VendorBill|null, copies: list<VendorBill>,
     *     receipts: list<Receipt>, receipts_taken_off: list<Receipt>,
     *     actions: array{record_payment: array{allowed: bool, refusals: list<Refusal>}, record_credit: array{allowed: bool, refusals: list<Refusal>}, void: array{allowed: bool, refusals: list<Refusal>}},
     * } figures as one of Payables::read()'s; settled in the order of its dates, a release as a minus with its reason, stands false for a release and for what one took off by then
     */
    public function on(VendorBill|int $bill, string $date): array
    {
        $bill = VendorBill::query()->with(['contact', 'lines.account', 'entry', 'copiedFrom'])->findOrFail($bill instanceof VendorBill ? $bill->id : $bill);
        $on = max(Dates::require($date), Dates::plain((string) $bill->bill_date));
        $void = DocumentVoid::query()->with('reversal')->where('document_type', VendorBill::DOCUMENT_TYPE)->where('document_id', $bill->id)->first();
        [$takenOff, $receipts] = Receipt::query()->with('removal')->where('document_type', VendorBill::DOCUMENT_TYPE)->where('document_id', $bill->id)->orderBy('id')->get()
            ->partition(static fn (Receipt $receipt): bool => $receipt->removal !== null);
        $credits = $bill->credits()->get();
        $voids = BillSettlements::voidDates(VendorCredit::DOCUMENT_TYPE, $credits->modelKeys());

        return [
            'document' => $bill,
            'on' => $on,
            'figures' => $this->payables->read([$bill], $on)[0],
            'lines' => array_values($bill->lines->all()),
            'entry' => $bill->entry,
            'settled' => $this->settled($bill, $on),
            'credits' => array_values($credits->map(static fn (VendorCredit $credit): array => [
                'document' => $credit, 'date' => Dates::plain((string) $credit->credit_date), 'amount' => $credit->total(), 'void_date' => $voids[$credit->id] ?? null,
            ])->all()),
            'void' => $void === null ? null : ['date' => Dates::plain((string) $void->void_date), 'reason' => $void->reason, 'entry' => $void->reversal, 'row' => $void],
            'copied_from' => $bill->copiedFrom,
            'copies' => array_values(VendorBill::query()->where('copied_from_vendor_bill_id', $bill->id)->orderBy('id')->get()->all()),
            'receipts' => array_values($receipts->all()),
            'receipts_taken_off' => array_values($takenOff->all()),
            'actions' => [
                'record_payment' => self::action($this->paymentRefusals($bill, $on)),
                'record_credit' => self::action($this->creditRefusals($bill, $on)),
                'void' => self::action($this->voids->refusalsOn($bill, $on)),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function settled(VendorBill $bill, string $on): array
    {
        $rows = array_values(array_filter($this->settlements->applicationsTo($bill->id), static fn (BillApplication $row): bool => Dates::plain((string) $row->applied_date) <= $on));
        $standing = array_map(static fn (BillApplication $row): int => $row->id, $this->settlements->standing($rows));
        usort($rows, static fn (BillApplication $a, BillApplication $b): int => [Dates::plain((string) $a->applied_date), $a->id] <=> [Dates::plain((string) $b->applied_date), $b->id]);
        $sources = BillSettlementForms::sources(array_map(static fn (BillApplication $row): array => ['line' => 1, 'vendor_bill_id' => $bill->id, 'from_type' => $row->from_type, 'from_id' => $row->from_id, 'amount_minor' => $row->amount_minor], $rows));

        return array_map(function (BillApplication $row) use ($sources, $standing, $on): array {
            $source = $sources["{$row->from_type} {$row->from_id}"];
            $stands = in_array($row->id, $standing, true);

            return [
                'application_id' => $row->id,
                'date' => Dates::plain((string) $row->applied_date),
                'from_type' => $row->from_type,
                'from_id' => $row->from_id,
                'label' => $source->label(),
                // "check 1210", or what the credit was for.
                'words' => $source instanceof BillPayment ? mb_substr(SettlementForms::methodAndReference($source->method, $source->reference), 2) : (string) $source->memo,
                'amount' => Money::ofMinor($row->amount_minor),
                'reason' => $row->reason,
                'stands' => $stands,
                'take_off' => $stands ? self::action($this->uses->refusalsOn($row, $on)) : null,
            ];
        }, $rows);
    }

    /** @return list<Refusal> */
    private function paymentRefusals(VendorBill $bill, string $on): array
    {
        $dates = $this->forms->dates($on, 'a payment', 'the payment');

        if (BillSettlementForms::billVoid($bill) === [] && $this->settlements->lowestOwedFrom($bill, $on) === 0) {
            return [...$dates, Refusal::of(Reasons::APPLICATION_OVER_OPEN_BALANCE, "Nothing is owed on {$bill->label()} any more, so there is nothing to pay on it.")];
        }

        return [...$dates, ...$this->forms->onBills($bill->contact_id, $on, [['line' => 1, 'vendor_bill_id' => $bill->id, 'from_type' => null, 'from_id' => null, 'amount_minor' => 1]], BillSettlementForms::bills([$bill->id]))];
    }

    /** @return list<Refusal> */
    private function creditRefusals(VendorBill $bill, string $on): array
    {
        $credited = array_sum(array_map(static fn (VendorCredit $credit): int => $credit->total_minor, $this->settlements->creditsFor($bill->id)));

        return [
            ...$this->forms->dates($on, 'a credit', 'the credit'),
            ...BillSettlementForms::billVoid($bill),
            ...($credited < $bill->total_minor ? [] : [Refusal::of(Reasons::CREDIT_OVER_BILL, "The credits for {$bill->label()} already come to the whole of it, {$bill->total()->format()}.")]),
        ];
    }

    /**
     * @param  list<Refusal>  $refusals
     * @return array{allowed: bool, refusals: list<Refusal>}
     */
    private static function action(array $refusals): array
    {
        return ['allowed' => $refusals === [], 'refusals' => $refusals];
    }
}
