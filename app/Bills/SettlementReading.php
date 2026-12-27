<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Banking\BankLineReading;
use App\Banking\BankStartReading;
use App\Banking\EntriesAtTheBank;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankStart;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;

/**
 * What BillPaymentReading, VendorCreditReading and CreditRefundReading read
 * alike: what a payment of bills or a vendor's credit was put on and what was
 * paid back of it by a day, what is left, what can be done with that, a
 * document's void, and what the bank has of it. It writes nothing and locks
 * nothing.
 *
 * What can be done with what is left is tried with a cent, as BillReading
 * tries a payment, against the rules of the forms that would do it:
 *  - use_credit: on a bill (CreditUses). One with nothing left says so, and so
 *    does a vendor that is owed nothing;
 *  - refund_credit: paid back by the vendor (VendorCreditRefunds).
 *
 * @phpstan-type Action array{allowed: bool, refusals: list<Refusal>}
 * @phpstan-type Settled array{application_id: int, date: string, bill: VendorBill, amount: Money, reason: string|null, own_form: bool, by_void: bool, stands: bool, take_off: Action|null}
 * @phpstan-type Refunded array{document: VendorCreditRefund, date: string, amount: Money, void_date: string|null, stands: bool}
 * @phpstan-type Figures array{amount_minor: int, kept_minor: int, applied_minor: int, refunded_minor: int, left_minor: int}
 * @phpstan-type AtTheBank array{matches: list<array{match: BankMatch, dates: list<string>, reconciled_through: string|null}>, start: BankStart|null, returned: BankMatch|null}
 */
final class SettlementReading
{
    public function __construct(
        private readonly BillSettlements $settlements,
        private readonly BillSettlementForms $forms,
        private readonly CreditUses $uses,
        private readonly EntriesAtTheBank $entries,
        private readonly BankLineReading $lines,
        private readonly BankStartReading $starts,
    ) {}

    /**
     * What it was put on and taken off again by a day, in the order of the dates: a release as a minus with its reason.
     *
     * @return list<Settled> own_form true for what the document's own form put on a bill, false for what was used later and for a release; by_void true for a release its void wrote; stands false for a release and for what one took off by then
     */
    public function settled(BillPayment|VendorCredit $source, string $on): array
    {
        $rows = array_values(array_filter($this->settlements->applicationsFrom($source), static fn (BillApplication $row): bool => Dates::plain((string) $row->applied_date) <= $on));
        $standing = array_map(static fn (BillApplication $row): int => $row->id, $this->settlements->standing($rows));
        usort($rows, static fn (BillApplication $a, BillApplication $b): int => [Dates::plain((string) $a->applied_date), $a->id] <=> [Dates::plain((string) $b->applied_date), $b->id]);
        $bills = BillSettlementForms::bills(array_map(static fn (BillApplication $row): int => $row->vendor_bill_id, $rows));
        $void = self::voidOf($source);

        return array_map(function (BillApplication $row) use ($source, $void, $bills, $standing, $on): array {
            $stands = in_array($row->id, $standing, true);

            /** @var VendorBill $bill */
            $bill = $bills->get($row->vendor_bill_id);

            return [
                'application_id' => $row->id,
                'date' => Dates::plain((string) $row->applied_date),
                'bill' => $bill,
                'amount' => Money::ofMinor($row->amount_minor),
                'reason' => $row->reason,
                'own_form' => $row->request_key === $source->request_key,
                'by_void' => $void !== null && $row->request_key === $void['row']->request_key,
                'stands' => $stands,
                'take_off' => $stands ? self::action($this->uses->refusalsOn($row, $on)) : null,
            ];
        }, $rows);
    }

    /**
     * What the vendor paid back of it by a day, in the order of the dates.
     *
     * @return list<Refunded> amount as drawn from this one, which may be less than the refund; stands false when the refund was void by then
     */
    public function refunds(BillPayment|VendorCredit $source, string $on): array
    {
        $draws = array_values(array_filter($this->settlements->drawsOn($source), static fn (array $draw): bool => $draw['date'] <= $on));
        usort($draws, static fn (array $a, array $b): int => [$a['date'], $a['refund']->id] <=> [$b['date'], $b['refund']->id]);

        return array_map(static fn (array $draw): array => [
            'document' => $draw['refund'], 'date' => $draw['date'], 'amount' => Money::ofMinor($draw['amount']), 'void_date' => $draw['void'], 'stands' => $draw['void'] === null || $draw['void'] > $on,
        ], $draws);
    }

    /**
     * Its amounts on a day. applied, refunded and left add up to its amount, until it is void: from then all three are zero.
     *
     * @param  list<Settled>  $settled  as settled() gives them for the day
     * @param  list<Refunded>  $refunds  as refunds() gives them for the day
     * @return Figures kept_minor: what its own form put on no bill, whatever became of it since
     */
    public function figures(BillPayment|VendorCredit $source, string $on, array $settled, array $refunds): array
    {
        $sum = static fn (array $rows): int => array_sum(array_map(static fn (array $row): int => $row['amount']->minor(), $rows));
        $void = BillSettlements::voidDate($source::DOCUMENT_TYPE, $source->id);

        return [
            'amount_minor' => BillSettlements::amountOf($source),
            'kept_minor' => BillSettlements::amountOf($source) - $sum(array_filter($settled, static fn (array $row): bool => $row['own_form'])),
            'applied_minor' => $sum($settled),
            'refunded_minor' => $void !== null && $void <= $on ? 0 : $sum(array_filter($refunds, static fn (array $row): bool => $row['stands'])),
            'left_minor' => $this->settlements->leftOn($source, $on),
        ];
    }

    /** @return Action whether what is left of it can be used on a bill that day */
    public function useCredit(BillPayment|VendorCredit $source, string $on): array
    {
        $refusals = [...$this->forms->dates($on, 'a use of a credit', 'the use'), ...$this->aCentOf($source, $on, Reasons::APPLICATION_OVER_CREDIT)];

        if ($refusals === [] && $this->settlements->openBills($source->contact_id, $on) === []) {
            $vendor = (string) Contact::query()->whereKey($source->contact_id)->value('name');
            $refusals[] = Refusal::of(Reasons::APPLICATION_OVER_OPEN_BALANCE, sprintf('Nothing is owed on a bill of %s on %s, so there is nothing to use it on.', $vendor, Dates::words($on)));
        }

        return self::action($refusals);
    }

    /** @return Action whether the vendor can pay back what is left of it that day */
    public function refundCredit(BillPayment|VendorCredit $source, string $on): array
    {
        return self::action([...$this->forms->dates($on, 'a refund', 'the refund'), ...$this->aCentOf($source, $on, Reasons::REFUND_OVER_CREDIT)]);
    }

    /**
     * What the bank has of a document's entry: the matches that hold it, each with its bank lines' dates and the
     * statement it is reconciled on; the bank start that settled it; and, of a payment the bank returned, the match of
     * its void.
     *
     * @return AtTheBank
     */
    public function atTheBank(int $entryId, ?DocumentVoid $void): array
    {
        return [
            'matches' => array_map(fn (BankMatch $match): array => [
                'match' => $match,
                'dates' => array_values(BankLine::query()->whereIn('id', BankMatchLine::query()->where('bank_match_id', $match->id)->whereNotNull('bank_line_id')->select('bank_line_id'))
                    ->orderBy('line_date')->orderBy('id')->get()->map(static fn (BankLine $line): string => Dates::plain((string) $line->line_date))->all()),
                'reconciled_through' => $this->lines->reconciledWith($match),
            ], $this->entries->matchesOf($entryId)),
            'start' => $this->starts->settling($entryId),
            'returned' => $void === null ? null : BankMatch::query()->where('made', 'returned')->where('document_type', 'void')->where('document_id', $void->id)->first(),
        ];
    }

    /**
     * A document's void as its page tells it, whenever it was: who recorded it is in the row (voided_by, voided_at).
     *
     * @return array{date: string, reason: string, entry: LedgerEntry, row: DocumentVoid}|null
     */
    public static function voidOf(BillPayment|VendorCredit|VendorCreditRefund $document): ?array
    {
        $void = DocumentVoid::query()->with('reversal')->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->first();

        return $void === null ? null : ['date' => Dates::plain((string) $void->void_date), 'reason' => $void->reason, 'entry' => $void->reversal, 'row' => $void];
    }

    /**
     * @param  list<Refusal>  $refusals
     * @return Action
     */
    public static function action(array $refusals): array
    {
        return ['allowed' => $refusals === [], 'refusals' => $refusals];
    }

    /** @return list<Refusal> why not even a cent can be taken from it that day */
    private function aCentOf(BillPayment|VendorCredit $source, string $on, string $over): array
    {
        $type = BillSettlements::typeOf($source);

        return $this->forms->fromSources($source->contact_id, $on, [['line' => 1, 'vendor_bill_id' => null, 'from_type' => $type, 'from_id' => $source->id, 'amount_minor' => 1]], ["{$type} {$source->id}" => $source], $over, false);
    }
}
