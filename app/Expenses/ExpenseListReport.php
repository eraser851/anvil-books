<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Models\LedgerAccount;

/**
 * A page of the expenses list, as ExpenseList read it. $rows are the page's
 * documents, newest first; everything else is of all the filter takes:
 *
 *  - $count: the documents listed, void ones among them when they are shown;
 *  - $voids: the void ones the filter takes, shown or left out;
 *  - $total: what the documents listed come to, a refund as a minus and a void
 *    one as nothing; $byVendor and $byMoneyAccount each add up to it, and so
 *    does $byAccount (their lines) with $ofBills;
 *  - $ofBills: the documents of bills, which have no lines: payments of bills,
 *    and refunds of vendors' credits as a minus; both zero without any;
 *  - $onAccount: their lines on the account asked for, or null when none was.
 */
final readonly class ExpenseListReport
{
    /**
     * @param  list<array{id: int, label: string, kind: string, date: string, method: string|null, reference: string|null, vendor_id: int|null, vendor: string|null, money_account: LedgerAccount, account: LedgerAccount|null, lines: int, account_words: string, amount: Money, receipts: int, void_date: string|null}>  $rows
     * @param  list<array{contact_id: int|null, vendor: string|null, amount: Money}>  $byVendor
     * @param  list<array{account: LedgerAccount, amount: Money}>  $byAccount
     * @param  array{bill_payments: Money, credits_refunded: Money}  $ofBills
     * @param  list<array{account: LedgerAccount, amount: Money}>  $byMoneyAccount
     */
    public function __construct(
        public ExpenseFilter $filter,
        public array $rows,
        public int $count,
        public int $voids,
        public Money $total,
        public array $byVendor,
        public array $byAccount,
        public array $ofBills,
        public array $byMoneyAccount,
        public ?Money $onAccount,
        public int $page,
        public int $lastPage,
    ) {}
}
