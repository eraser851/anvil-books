<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Models\LedgerAccount;

/**
 * What was paid to each vendor in a calendar year (the expenses plan's X18),
 * by bank and by card, whatever the business's fiscal year: its expenses and
 * sales tax payments dated in the year, less its refunds dated in it. A void
 * document counts nothing, also when it is voided in a later year. By card is
 * paid from, or refunded to, a card account; by bank, a bank account.
 *
 * With bills (the bills plan's section G) its payments of bills count too, each
 * whole on the day it was paid, less what it paid back of its credits. A bill
 * itself is never counted, nor is putting a credit on one.
 *
 * Every vendor with a document that counts is a row, also one that comes to
 * zero; the documents with no vendor are the last row (contact_id and vendor
 * null: NO_VENDOR). A contact no longer marked a vendor keeps its row.
 *
 * Only documents are read: a payment made by a journal entry is not counted,
 * and the page says so (NOT_COUNTED, beside SENTENCE).
 */
final class PaidToVendors
{
    /** The sentence under the totals, as the plan gives it. */
    public const SENTENCE = 'These are totals of what you recorded as paid. Some businesses use them to decide which vendors get a year-end information return; which ones do is a question for your accountant. Nothing here is tax advice.';

    public const NOT_COUNTED = 'Payments made by journal entry are not counted, because the documents are the record.';

    public const NO_VENDOR = 'No vendor';

    /**
     * @return array{
     *     year: int, from: string, to: string,
     *     rows: list<array{contact_id: int|null, vendor: string|null, by_bank: Money, by_card: Money, total: Money}>,
     *     by_bank: Money, by_card: Money, total: Money,
     * }
     */
    public function in(int $year): array
    {
        $from = sprintf('%04d-01-01', $year);
        $to = sprintf('%04d-12-31', $year);
        $cards = LedgerAccount::query()->where('subtype', CardAccounts::SUBTYPE)->pluck('id')->all();
        $sums = [];

        foreach (ExpenseRows::totals(new ExpenseFilter($from, $to)) as $total) {
            $key = $total['contact_id'] ?? 0;
            $sums[$key] ??= ['by_bank' => Money::zero(), 'by_card' => Money::zero(), 'total' => Money::zero()];

            foreach ([in_array($total['account_id'], $cards, true) ? 'by_card' : 'by_bank', 'total'] as $column) {
                $sums[$key][$column] = $sums[$key][$column]->plus($total['amount']);
            }
        }

        return [
            'year' => $year,
            'from' => $from,
            'to' => $to,
            'rows' => array_map(static fn (array $vendor): array => $vendor + $sums[$vendor['contact_id'] ?? 0], VendorReading::named(array_keys($sums))),
            'by_bank' => Money::sum(array_column($sums, 'by_bank')),
            'by_card' => Money::sum(array_column($sums, 'by_card')),
            'total' => Money::sum(array_column($sums, 'total')),
        ];
    }

    /** @return array<int, Money> each vendor's total in the year, by contact id */
    public function byContact(int $year): array
    {
        $totals = [];

        foreach ($this->in($year)['rows'] as $row) {
            if ($row['contact_id'] !== null) {
                $totals[$row['contact_id']] = $row['total'];
            }
        }

        return $totals;
    }
}
