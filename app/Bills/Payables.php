<?php

namespace App\Bills;

use App\Expenses\VendorReading;
use App\Invoicing\Receivables;
use App\Ledger\Dates;
use App\Ledger\Reports\ByContact;
use App\Models\VendorBill;
use InvalidArgumentException;

/**
 * What you owe on any date (the bills plan's section G), the twin of
 * App\Invoicing\Receivables: every bill dated on or before the date, with what
 * is owed on it that day (BillSettlements, never today's), its days late and
 * its age; each vendor's row; the credit each vendor holds; and the ledger's
 * payables beside them, with the difference and what it comes from
 * (WhatYouOweReport), so a page can say "the total equals 2100 Accounts
 * payable" or name what differs.
 *
 *  - Days late are the date less the due date, and 0 for a bill not yet due,
 *    never a minus; due today is not late.
 *  - Ages: not due (0 days), 1 to 30, 31 to 60, 61 to 90, over 90; a bill
 *    exactly 90 days late is in 61 to 90.
 *  - The credit a vendor holds (a vendor credit, or what a payment left over)
 *    is its own column, as a minus, so a vendor's total is what payables hold
 *    for it.
 *  - One status for each bill, the first that applies: void (voided on or
 *    before the date), paid (nothing owed), overdue, part paid (something paid
 *    or credited), open.
 *
 * Vendors by name, as the expenses' readings list them; one whose row is all
 * zero is left out. Bills in the order they were due, then by their own dates,
 * then as recorded. Money is in whole cents, and days are whole numbers.
 *
 * While no payables start date is set there is no bill, and payables are kept
 * by journal entry: no vendor is listed, and what the account holds stands
 * beside a total of zero.
 *
 * Queries: a fixed number for every 500 bills, whatever the number of vendors.
 */
final class Payables
{
    public const STATUS_VOID = 'void';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_PART_PAID = 'part_paid';

    public const STATUS_OPEN = 'open';

    /** How each status reads. */
    public const STATUS_LABELS = [
        self::STATUS_VOID => 'Void',
        self::STATUS_PAID => 'Paid',
        self::STATUS_OVERDUE => 'Overdue',
        self::STATUS_PART_PAID => 'Part paid',
        self::STATUS_OPEN => 'Open',
    ];

    /** The ages, their headings, and the days late each takes. */
    public const BUCKETS = [
        ['key' => 'not-due', 'label' => 'Not due', 'from' => 0, 'to' => 0],
        ['key' => '1-30', 'label' => '1 to 30 days', 'from' => 1, 'to' => 30],
        ['key' => '31-60', 'label' => '31 to 60', 'from' => 31, 'to' => 60],
        ['key' => '61-90', 'label' => '61 to 90', 'from' => 61, 'to' => 90],
        ['key' => 'over-90', 'label' => 'Over 90', 'from' => 91, 'to' => null],
    ];

    public function __construct(
        private readonly BillSettlements $settlements,
        private readonly PayablesSettings $settings,
        private readonly PayablesLedger $ledger,
        private readonly CarriedInCheck $carriedIn,
        private readonly ByContact $byContact,
    ) {}

    /** What you owe on a date, every vendor. */
    public function owedOn(string $date): WhatYouOweReport
    {
        Dates::require($date);
        $start = $this->settings->startDate();
        $open = array_values(array_filter($this->billsOn($date), static fn (array $bill): bool => $bill['owed_minor'] !== 0));
        $held = $this->byContact->on($date)->payables;
        $zero = array_fill_keys(array_column(self::BUCKETS, 'key'), 0);
        $totals = ['buckets' => $zero, 'credit_minor' => 0, 'total_minor' => 0];
        [$ledger, $rows] = [[], []];

        foreach ($held['rows'] as $row) {
            $ledger[$row['contact_id'] ?? 0] = $row['amount']->minor();
        }

        $vendors = array_fill_keys(array_unique([...array_column($open, 'contact_id'), ...array_keys($start === null ? [] : $ledger)]), ['buckets' => $zero, 'credit_minor' => 0]);

        foreach ($open as $bill) {
            $vendors[$bill['contact_id']]['buckets'][$bill['bucket']] += $bill['owed_minor'];
        }

        foreach ($this->settlements->leftOfEach($date) as $source) {
            $vendors[$source['contact_id']] ??= ['buckets' => $zero, 'credit_minor' => 0];
            $vendors[$source['contact_id']]['credit_minor'] -= $source['left'];
        }

        foreach (VendorReading::named(array_keys($vendors)) as $vendor) {
            $of = $vendors[$vendor['contact_id'] ?? 0];
            $total = array_sum($of['buckets']) + $of['credit_minor'];
            $payables = $ledger[$vendor['contact_id'] ?? 0] ?? 0;

            if ($total === 0 && $of['credit_minor'] === 0 && $payables === 0) {
                continue;
            }

            foreach ($of['buckets'] as $key => $amount) {
                $totals['buckets'][$key] += $amount;
            }

            $totals['credit_minor'] += $of['credit_minor'];
            $totals['total_minor'] += $total;
            $rows[] = ['contact_id' => $vendor['contact_id'], 'vendor' => $vendor['vendor'] ?? 'No contact'] + $of + ['total_minor' => $total, 'payables_minor' => $payables, 'difference_minor' => $total - $payables];
        }

        $overdue = array_values(array_filter($open, static fn (array $bill): bool => $bill['days_late'] > 0));

        return new WhatYouOweReport(
            date: $date,
            startDate: $start,
            account: $held['account'],
            buckets: array_map(static fn (array $bucket): array => ['key' => $bucket['key'], 'label' => $bucket['label']], self::BUCKETS),
            vendors: $rows,
            bills: $open,
            totals: $totals,
            payablesMinor: $held['total']->minor(),
            differenceMinor: $totals['total_minor'] - $held['total']->minor(),
            overdueMinor: array_sum(array_column($overdue, 'owed_minor')),
            overdueCount: count($overdue),
            from: $this->whereADifferenceIsFrom($rows, $totals['total_minor'] - $held['total']->minor(), $date, $start),
        );
    }

    /**
     * Every bill (recorded or carried in) dated on or before the date, of every vendor or one, each with its figures
     * and its one status on that date, in the order they were due.
     *
     * @return list<array{bill_id: int, label: string, number: string|null, carried_in: bool, contact_id: int, bill_date: string, due_date: string, total_minor: int, owed_minor: int, settled_minor: int, void_date: string|null, status: string, status_label: string, days_late: int, bucket: string}>
     */
    public function billsOn(string $date, ?int $contactId = null): array
    {
        Dates::require($date);
        $bills = VendorBill::query()->where('bill_date', '<=', $date)->orderBy('id');

        if ($contactId !== null) {
            $bills->where('contact_id', $contactId);
        }

        return $this->read($bills->get()->all(), $date);
    }

    /**
     * These bills as billsOn() gives them. One dated after the date is read on its own day, so nothing recorded ahead goes unseen in a list.
     *
     * @param  list<VendorBill>  $bills
     * @return list<array{bill_id: int, label: string, number: string|null, carried_in: bool, contact_id: int, bill_date: string, due_date: string, total_minor: int, owed_minor: int, settled_minor: int, void_date: string|null, status: string, status_label: string, days_late: int, bucket: string}>
     */
    public function read(array $bills, string $date): array
    {
        $rows = $byDay = [];

        foreach ($bills as $bill) {
            $byDay[max(Dates::require($date), Dates::plain((string) $bill->bill_date))][] = $bill;
        }

        foreach ($byDay as $day => $of) {
            $day = (string) $day;
            $owed = $this->settlements->owedOnEach($of, $day);
            $voids = BillSettlements::voidDates(VendorBill::DOCUMENT_TYPE, array_keys($owed), $day);

            foreach ($of as $bill) {
                $rows[] = self::row($bill, $owed[$bill->id], $voids[$bill->id] ?? null, $day);
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a['due_date'], $a['bill_date'], $a['bill_id']] <=> [$b['due_date'], $b['bill_date'], $b['bill_id']]);

        return $rows;
    }

    /** The age a number of days late falls in. */
    public static function bucket(int $daysLate): string
    {
        foreach (self::BUCKETS as $bucket) {
            if ($daysLate >= $bucket['from'] && ($bucket['to'] === null || $daysLate <= $bucket['to'])) {
                return $bucket['key'];
            }
        }

        throw new InvalidArgumentException('Days late are never below zero.');
    }

    /** @return array{bill_id: int, label: string, number: string|null, carried_in: bool, contact_id: int, bill_date: string, due_date: string, total_minor: int, owed_minor: int, settled_minor: int, void_date: string|null, status: string, status_label: string, days_late: int, bucket: string} */
    private static function row(VendorBill $bill, int $owed, ?string $void, string $date): array
    {
        $due = Dates::plain((string) $bill->due_date);
        $days = Receivables::daysPastDue($due, $date);
        $settled = $void === null ? $bill->total_minor - $owed : 0;
        $status = match (true) {
            $void !== null => self::STATUS_VOID,
            $owed === 0 => self::STATUS_PAID,
            $days > 0 => self::STATUS_OVERDUE,
            $settled !== 0 => self::STATUS_PART_PAID,
            default => self::STATUS_OPEN,
        };

        return [
            'bill_id' => $bill->id,
            'label' => $bill->label(),
            'number' => $bill->number,
            'carried_in' => $bill->isCarriedIn(),
            'contact_id' => $bill->contact_id,
            'bill_date' => Dates::plain((string) $bill->bill_date),
            'due_date' => $due,
            'total_minor' => $bill->total_minor,
            'owed_minor' => $owed,
            'settled_minor' => $settled,
            'void_date' => $void,
            'status' => $status,
            'status_label' => self::STATUS_LABELS[$status],
            'days_late' => $days,
            'bucket' => self::bucket($days),
        ];
    }

    /**
     * What a difference comes from (WhatYouOweReport's constants), or null when every vendor's total is what payables hold for it.
     *
     * @param  list<array{contact_id: int|null, difference_minor: int, ...}>  $rows
     */
    private function whereADifferenceIsFrom(array $rows, int $difference, string $date, ?string $start): ?string
    {
        $apart = array_filter(array_column($rows, 'difference_minor'));

        if ($apart === [] && $difference === 0) {
            return null;
        }

        if ($start === null || $date < $start) {
            return $start === null ? WhatYouOweReport::NOT_STARTED : WhatYouOweReport::BEFORE_THE_START;
        }

        // From the start date a difference is of what was carried in when each vendor's is its carried-in items less what payables hold for it from before.
        $before = $this->ledger->read($start, $date)['before'];
        $carriedIn = array_column($this->carriedIn->byVendor(), 'net', 'contact_id');

        foreach ($rows as $row) {
            $contact = $row['contact_id'] ?? 0;

            if ($row['difference_minor'] !== ($carriedIn[$contact] ?? 0) + ($before[$contact] ?? 0)) {
                return WhatYouOweReport::IN_THE_DOCUMENTS;
            }
        }

        return WhatYouOweReport::CARRIED_IN;
    }
}
