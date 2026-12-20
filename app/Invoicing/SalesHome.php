<?php

namespace App\Invoicing;

use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\Contact;

/**
 * Home's sales figures on a date (the approved home sheet), each defined in
 * one line:
 *
 *  - owed to you: open invoices less credits, the aging's total, which
 *    equals the receivables account on the date;
 *  - overdue: the open balances of invoices past their due date (due today
 *    is not overdue), and how many invoices;
 *  - credits: what customers paid in or were credited and is not yet applied
 *    or refunded, as a plain amount;
 *  - most overdue: up to five open invoices past their due date, the longest
 *    overdue first (then the earlier due date, then the order written);
 *  - closed through: the lock date, or null.
 *
 * All from one aging (Receivables), so a fixed number of queries.
 */
final class SalesHome
{
    public const MOST_OVERDUE = 5;

    public function __construct(
        private readonly Receivables $receivables,
        private readonly Lock $lock,
    ) {}

    /**
     * @return array{
     *     date: string, owed_minor: int, overdue_minor: int, overdue_count: int, credits_minor: int,
     *     receivables_minor: int, difference_minor: int,
     *     most_overdue: list<array{invoice_id: int, number: string, label: string, carried_in: bool, contact_id: int, customer: string, due_date: string, days_past_due: int, open_minor: int}>,
     *     closed_through: string|null,
     * }
     */
    public function on(string $date): array
    {
        Dates::require($date);
        $aging = $this->receivables->agingOn($date);
        $overdue = array_values(array_filter($aging->invoices, static fn (array $invoice): bool => $invoice['days_past_due'] > 0));
        usort($overdue, static fn (array $a, array $b): int => [$b['days_past_due'], $a['due_date'], $a['invoice_id']] <=> [$a['days_past_due'], $b['due_date'], $b['invoice_id']]);
        $overdue = array_slice($overdue, 0, self::MOST_OVERDUE);
        $names = Contact::query()->whereIn('id', array_column($overdue, 'contact_id') ?: [0])->pluck('name', 'id')->all();

        return [
            'date' => $date,
            'owed_minor' => $aging->owedMinor,
            'overdue_minor' => $aging->overdueMinor,
            'overdue_count' => $aging->overdueCount,
            'credits_minor' => $aging->creditsMinor,
            'receivables_minor' => $aging->receivablesMinor,
            'difference_minor' => $aging->differenceMinor,
            'most_overdue' => array_map(static fn (array $invoice): array => [
                'invoice_id' => $invoice['invoice_id'],
                'number' => $invoice['number'],
                'label' => $invoice['carried_in'] ? "Invoice {$invoice['number']}" : $invoice['number'],
                'carried_in' => $invoice['carried_in'],
                'contact_id' => $invoice['contact_id'],
                'customer' => (string) ($names[$invoice['contact_id']] ?? ''),
                'due_date' => $invoice['due_date'],
                'days_past_due' => $invoice['days_past_due'],
                'open_minor' => $invoice['open_minor'],
            ], $overdue),
            'closed_through' => $this->lock->closedThrough(),
        ];
    }
}
