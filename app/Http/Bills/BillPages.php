<?php

namespace App\Http\Bills;

use Anvil\Core\Clock;
use App\Bills\BillReading;
use App\Http\Books\Problems;
use App\Http\Expenses\DocumentPages;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\BillApplication;
use App\Models\VendorBill;
use Illuminate\Http\Response;

/**
 * A bill's own page (mockups/books-0.11, BM280 to BM284 and BM315), drawn from
 * App\Bills\BillReading, for the controllers that show it: the bill's own, and
 * its receipts'.
 */
final class BillPages
{
    public function __construct(
        private readonly BillReading $reading,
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
