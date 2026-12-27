<?php

namespace App\Http\Bills;

use Anvil\Core\Clock;
use App\Bills\BillPaymentReading;
use App\Bills\BillReading;
use App\Bills\BillSettlements;
use App\Bills\BillVoids;
use App\Bills\CreditRefundReading;
use App\Bills\SettlementReading;
use App\Bills\VendorCreditReading;
use App\Expenses\Receipts;
use App\Http\Banking\AtTheBank;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Expenses\DocumentPages;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Http\Response;

/**
 * The own pages of a bill (mockups/books-0.11, BM280 to BM284 and BM315), a
 * payment of bills (BM292 to BM295), a vendor credit (BM298 and BM299) and a
 * refund of one (BM302), each drawn from its reading (App\Bills), for the
 * controllers that show it: the document's own, and its receipts'.
 */
final class BillPages
{
    public function __construct(
        private readonly BillReading $reading,
        private readonly BillPaymentReading $payments,
        private readonly VendorCreditReading $credits,
        private readonly CreditRefundReading $refunds,
        private readonly AtTheBank $atTheBank,
        private readonly Lock $lock,
    ) {}

    /** @param Problems|null $problems why a receipt wasn't added */
    public function bill(VendorBill $bill, ?Problems $problems = null): Response
    {
        $read = $this->reading->on($bill, Clock::date());
        $bill = $read['document'];
        $names = DocumentPages::names([$bill->recorded_by, $read['void']['row']->voided_by ?? null]);
        $dated = Dates::plain((string) $bill->bill_date);
        $through = $this->lock->closedThrough();
        $closed = $through !== null && $dated <= $through;

        return response()->view('expenses.bills.show', [
            'receipts' => DocumentPages::receipts($bill, $read['receipts'], $read['receipts_taken_off']),
            'recordedBy' => $names[$bill->recorded_by] ?? null,
            'voidedBy' => $read['void'] === null ? null : ($names[$read['void']['row']->voided_by] ?? null),
            'inClosedBooks' => $closed && ! $bill->isCarriedIn(),
            'laterVoid' => $closed && $read['void'] !== null && $read['void']['date'] > $through ? self::laterVoid($read) : null,
            'creditsBeside' => self::creditsBeside($read),
            'problems' => $problems ?? new Problems,
            'news' => session('news'),
        ] + $read, $problems === null ? 200 : 422);
    }

    public function payment(BillPayment $payment): Response
    {
        $read = $this->payments->on($payment, Clock::date());

        return response()->view('expenses.bills.payments.show', [
            'atTheBank' => $this->atTheBank->of($read['document']->entry_id, $read['void'] === null),
            'news' => session('news'),
        ] + self::people($read) + $read);
    }

    /** @param Problems|null $problems why a receipt wasn't added */
    public function credit(VendorCredit $credit, ?Problems $problems = null): Response
    {
        $read = $this->credits->on($credit, Clock::date());

        return response()->view('expenses.bills.credits.show', [
            'receipts' => DocumentPages::receipts($read['document'], $read['receipts'], $read['receipts_taken_off']),
            'problems' => $problems ?? new Problems,
            'news' => session('news'),
        ] + self::people($read) + $read, $problems === null ? 200 : 422);
    }

    public function refund(VendorCreditRefund $refund): Response
    {
        $read = $this->refunds->on($refund, Clock::date());

        return response()->view('expenses.bills.refunds.show', [
            'atTheBank' => $this->atTheBank->of($read['document']->entry_id, $read['void'] === null),
            'news' => session('news'),
        ] + self::people($read) + $read);
    }

    /**
     * The void document a copy corrects, as the copy's form tells it; null when it is not void.
     *
     * @return array{label: string, id: int, void_date: string, entry: LedgerEntry, note: string, receipts: list<Receipt>}|null
     */
    public static function copied(BillPayment|VendorCredit $document): ?array
    {
        $void = SettlementReading::voidOf($document);

        if ($void === null) {
            return null;
        }

        $was = BillSettlements::dateOf($document);
        $form = app(BillVoids::class)->copyForm($document);
        $starts = $form['payment_date'] ?? $form['credit_date'];

        return [
            'label' => $document->label(), 'id' => $document->id, 'void_date' => $void['date'], 'entry' => $void['entry'],
            'note' => match (true) {
                $starts === $was => '',
                $starts === $void['date'] => 'What it was put on is owed again from '.Figures::words($starts).', so the copy is dated then. ',
                default => 'Its date, '.Figures::words($was).', is in closed books, so the copy is dated '.Figures::words($starts).'. ',
            },
            'receipts' => $document instanceof VendorCredit ? array_values(Receipts::of($document)->all()) : [],
        ];
    }

    /**
     * Who recorded a document and who voided it, by name.
     *
     * @param  array<string, mixed>  $read  a reading's
     * @return array{recordedBy: string|null, voidedBy: string|null}
     */
    private static function people(array $read): array
    {
        $voided = $read['void']['row']->voided_by ?? null;
        $names = DocumentPages::names([$read['document']->recorded_by, $voided]);

        return ['recordedBy' => $names[$read['document']->recorded_by] ?? null, 'voidedBy' => $voided === null ? null : ($names[$voided] ?? null)];
    }

    /**
     * What the void of a bill in closed books does where: "October keeps its figures, and the void lowers costs in November."
     *
     * @param  array<string, mixed>  $read  BillReading's
     */
    private static function laterVoid(array $read): string
    {
        $costs = array_filter($read['lines'], static fn ($line): bool => $line->account->type !== 'expense') === [];

        return sprintf(
            '%s keeps its figures, and the void %s %s.',
            ExpenseWords::month(Dates::plain((string) $read['document']->bill_date), $read['void']['date']), $costs ? 'lowers costs in' : 'counts in',
            ExpenseWords::month($read['void']['date'], $read['void']['date']),
        );
    }

    /**
     * The credits recorded for the bill that its table does not show whole: a void one, and one the bill had no room
     * for, which is the vendor's to use elsewhere.
     *
     * @param  array<string, mixed>  $read  BillReading's
     * @return list<array<string, mixed>> of its credits
     */
    private static function creditsBeside(array $read): array
    {
        $on = [];

        foreach ($read['settled'] as $row) {
            if ($row['from_type'] === BillApplication::FROM_CREDIT) {
                $on[$row['from_id']] = ($on[$row['from_id']] ?? 0) + $row['amount']->minor();
            }
        }

        return array_values(array_filter($read['credits'], static fn (array $credit): bool => $credit['void_date'] !== null || ($on[$credit['document']->id] ?? 0) !== $credit['amount']->minor()));
    }
}
