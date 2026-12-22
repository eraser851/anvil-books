<?php

namespace App\Expenses;

use App\Ledger\Dates;
use App\Models\Expense;
use InvalidArgumentException;

/**
 * Which documents of the expenses table a reading takes (the expenses plan's
 * section J): the three kinds, by any of these together. Each left out leaves
 * nothing out.
 *
 *  - from, to: the document's own date (expense_date), both days included;
 *  - contactId: its vendor;
 *  - lineAccountId: an account that any of its lines is on;
 *  - moneyAccountId: the bank or card account it was paid from, or into;
 *  - kind: "expense", "vendor_refund" or "sales_tax_payment";
 *  - noReceipt: only those with no receipt now (one taken off does not count);
 *  - showVoids: void documents too. They are left out otherwise, whatever the
 *    date of the void.
 */
final readonly class ExpenseFilter
{
    public const KINDS = [Expense::KIND_EXPENSE, Expense::KIND_VENDOR_REFUND, Expense::KIND_SALES_TAX_PAYMENT];

    /** @throws InvalidArgumentException a date that is not one, a range that ends before it starts, or a kind there is none of */
    public function __construct(
        public ?string $from = null,
        public ?string $to = null,
        public ?int $contactId = null,
        public ?int $lineAccountId = null,
        public ?int $moneyAccountId = null,
        public ?string $kind = null,
        public bool $noReceipt = false,
        public bool $showVoids = false,
    ) {
        foreach (array_filter([$from, $to], static fn (?string $date): bool => $date !== null) as $date) {
            Dates::require($date);
        }

        if ($from !== null && $to !== null && $to < $from) {
            throw new InvalidArgumentException("The range ends ({$to}) before it starts ({$from}).");
        }

        if ($kind !== null && ! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("\"{$kind}\" is not a kind of expense.");
        }
    }
}
