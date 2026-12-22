<?php

namespace App\Http\Expenses;

use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Http\Books\Figures;
use App\Ledger\Dates;
use App\Ledger\Reports\IncomeStatement;
use App\Models\LedgerAccount;

/**
 * "Why this total differs from May's income statement" (mockups/books-0.8,
 * BM131): a document voided after the dates a list shows counts nothing in the
 * list, whatever the date of its void, while the ledger keeps it in its own
 * month and lowers the month of the void. Said only where a list shows voids
 * and holds such a document. The figures are the income statement's.
 */
final class LaterVoids
{
    /** The most documents the note names; it says how many more there are. */
    private const MOST = 5;

    public function __construct(
        private readonly ExpenseList $list,
        private readonly IncomeStatement $statement,
    ) {}

    /**
     * The note for a list, or null when it needs none. A document's figures (account, what its account shows for the
     * list's dates, and for the void's month) are given when it has one line, on an income or expense account; the
     * month words are null when the list's dates are not one whole month.
     *
     * @return array{month: string|null, more: int, documents: list<array{id: int, label: string, amount: string, void_date: string, entry_id: int, entry: string, void_month: string, figures: array{account: string, shown: string, void_month: string}|null}>}|null
     */
    public function for(ExpenseFilter $filter): ?array
    {
        $rows = $this->list->voidedLater($filter);

        if ($rows === [] || $filter->from === null || $filter->to === null) {
            return null;
        }

        $wholeMonth = $filter->from === self::monthStart($filter->to) && Dates::isMonthEnd($filter->to);
        $documents = [];

        foreach (array_slice($rows, 0, self::MOST) as $row) {
            $account = $row['account'];
            $documents[] = [
                'id' => $row['id'], 'label' => $row['label'], 'amount' => Figures::money($row['amount']),
                'void_date' => $row['void_date'], 'entry_id' => $row['entry_id'], 'entry' => $row['entry'],
                'void_month' => ExpenseWords::month($row['void_date'], $filter->to),
                'figures' => $account === null || ! in_array($account->type, ['income', 'expense'], true) ? null : [
                    'account' => ExpenseWords::account($account),
                    'shown' => $this->figure($account, $filter->from, $filter->to),
                    'void_month' => $this->figure($account, self::monthStart($row['void_date']), Dates::monthEnd($row['void_date'])),
                ],
            ];
        }

        return ['month' => $wholeMonth ? Dates::parse($filter->to)->format('F') : null, 'more' => max(0, count($rows) - self::MOST), 'documents' => $documents];
    }

    /** An account's figure on the income statement for some dates, as the statement writes it. */
    private function figure(LedgerAccount $account, string $from, string $to): string
    {
        foreach ($this->statement->between($from, $to)->parts as $part) {
            foreach ($part['rows'] as $row) {
                if ($row['account']->id === $account->id) {
                    return Figures::bracketed($row['amount']);
                }
            }
        }

        return '0.00';
    }

    private static function monthStart(string $date): string
    {
        return substr($date, 0, 8).'01';
    }
}
