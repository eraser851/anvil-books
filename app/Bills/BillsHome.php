<?php

namespace App\Bills;

use App\Ledger\Dates;

/**
 * Home's figures of bills on a date (the bills plan's section G), the twin of
 * App\Invoicing\SalesHome, each defined in one line:
 *
 *  - you owe: the open bills less the credits vendors hold, what you owe's
 *    total, beside what payables hold in the ledger;
 *  - overdue: what is owed on bills past their due date (due today is not
 *    overdue), and how many;
 *  - due soon: what is owed on bills due from the day itself to DUE_SOON days
 *    after it, and how many, so no bill is in both;
 *  - credits: what vendors hold of yours, as a plain amount.
 *
 * All from one reading (Payables). Null while no payables start date is set:
 * there are no bills, and Home says what it did.
 */
final class BillsHome
{
    /** "Due in the next 7 days". */
    public const DUE_SOON = 7;

    public function __construct(
        private readonly Payables $payables,
        private readonly PayablesSettings $settings,
    ) {}

    /**
     * Whether a bill is due soon on a day: dated by then, still owed something, and due that day or in the DUE_SOON after it.
     *
     * @param  array{bill_date: string, due_date: string, owed_minor: int, ...}  $bill  as Payables gives it
     */
    public static function isDueSoon(array $bill, string $date): bool
    {
        return $bill['owed_minor'] !== 0 && $bill['bill_date'] <= $date && $bill['due_date'] >= $date && $bill['due_date'] <= Dates::addDays($date, self::DUE_SOON);
    }

    /** @return array{date: string, owed_minor: int, payables_minor: int, difference_minor: int, overdue_minor: int, overdue_count: int, due_soon_minor: int, due_soon_count: int, due_soon_through: string, credits_minor: int}|null */
    public function on(string $date): ?array
    {
        Dates::require($date);

        if ($this->settings->startDate() === null) {
            return null;
        }

        $report = $this->payables->owedOn($date);
        $soon = array_filter($report->bills, static fn (array $bill): bool => self::isDueSoon($bill, $date));

        return [
            'date' => $date,
            'owed_minor' => $report->owedMinor(),
            'payables_minor' => $report->payablesMinor,
            'difference_minor' => $report->differenceMinor,
            'overdue_minor' => $report->overdueMinor,
            'overdue_count' => $report->overdueCount,
            'due_soon_minor' => array_sum(array_column($soon, 'owed_minor')),
            'due_soon_count' => count($soon),
            'due_soon_through' => Dates::addDays($date, self::DUE_SOON),
            'credits_minor' => $report->creditsMinor(),
        ];
    }

    /** The bills still open at the end of a day, for the page that closes a year (the bills plan's section J): it says so, and refuses nothing. @return array{count: int, owed_minor: int}|null */
    public function openAt(string $date): ?array
    {
        Dates::require($date);

        if ($this->settings->startDate() === null) {
            return null;
        }

        $report = $this->payables->owedOn($date);

        return ['count' => count($report->bills), 'owed_minor' => $report->owedMinor()];
    }
}
