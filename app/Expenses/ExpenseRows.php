<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Bills\BillMoney;
use App\Models\Expense;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The queries and sums the readings of expenses share, so the list, its CSV,
 * a vendor's page, the year totals and Home count alike:
 *
 *  - an expense and a sales tax payment count as they are, a vendor refund as
 *    a minus (money a vendor paid back);
 *  - a void document counts nothing, whatever the date of its void: these are
 *    totals of documents, not of the ledger, which keeps the document in its
 *    own month and the void in the void's;
 *  - payments of bills, and refunds of vendors' credits as a minus, count
 *    beside them in totals() and total() (App\Bills\BillMoney). They have no
 *    lines, so lineTotals() is of the expenses table alone.
 *
 * matching() and listed() are of the expenses table alone too: BillMoney has
 * its own.
 *
 * Sums are grouped by kind and turned around here, so they are plain sums on
 * every engine, and are read through Money.
 */
final class ExpenseRows
{
    /** Whether anything here is recorded: an expense, a refund, a tax payment, a payment of bills or a refund of a vendor's credit. */
    public static function exist(): bool
    {
        return Expense::query()->exists() || BillMoney::exists();
    }

    /** The expenses, refunds and tax payments a filter takes, void ones included, each with its void ("voids", empty for one that stands). */
    public static function matching(ExpenseFilter $filter): Builder
    {
        return DB::table('expenses')
            ->leftJoin('voids', static function ($join): void {
                $join->on('voids.document_id', '=', 'expenses.id')->where('voids.document_type', '=', Expense::DOCUMENT_TYPE);
            })
            ->when($filter->from !== null, static fn (Builder $query) => $query->where('expenses.expense_date', '>=', $filter->from))
            ->when($filter->to !== null, static fn (Builder $query) => $query->where('expenses.expense_date', '<=', $filter->to))
            ->when($filter->contactId !== null, static fn (Builder $query) => $query->where('expenses.contact_id', $filter->contactId))
            ->when($filter->moneyAccountId !== null, static fn (Builder $query) => $query->where('expenses.account_id', $filter->moneyAccountId))
            ->when($filter->kind !== null, static fn (Builder $query) => $query->where('expenses.kind', $filter->kind))
            ->when($filter->lineAccountId !== null, static fn (Builder $query) => $query->whereExists(static function (Builder $lines) use ($filter): void {
                $lines->from('expense_lines as named')->whereColumn('named.expense_id', 'expenses.id')->where('named.account_id', $filter->lineAccountId);
            }))
            ->when($filter->noReceipt, static fn (Builder $query) => $query->whereNotExists(self::standingReceipts()->whereColumn('receipts.document_id', 'expenses.id')));
    }

    /** The expenses, refunds and tax payments a filter lists: those it takes, void ones only when it shows them. */
    public static function listed(ExpenseFilter $filter): Builder
    {
        return self::matching($filter)->when(! $filter->showVoids, static fn (Builder $query) => $query->whereNull('voids.id'));
    }

    /** The receipts kept with expenses (or with transfers) and not taken off. */
    public static function standingReceipts(string $documentType = Expense::DOCUMENT_TYPE): Builder
    {
        return DB::table('receipts')
            ->leftJoin('receipt_removals', 'receipt_removals.receipt_id', '=', 'receipts.id')
            ->where('receipts.document_type', $documentType)
            ->whereNull('receipt_removals.id');
    }

    /**
     * What a filter's documents come to, void ones left out, for each vendor
     * (null: none) and bank or card account.
     *
     * @return list<array{contact_id: int|null, account_id: int, amount: Money}>
     */
    public static function totals(ExpenseFilter $filter): array
    {
        $totals = [];

        $sums = self::matching($filter)->whereNull('voids.id')
            ->groupBy('expenses.contact_id', 'expenses.account_id', 'expenses.kind')
            ->select('expenses.contact_id', 'expenses.account_id', 'expenses.kind', DB::raw('SUM(expenses.amount_minor) AS total'))
            ->get();

        foreach ($sums as $sum) {
            $contactId = $sum->contact_id === null ? null : (int) $sum->contact_id;
            $key = ($contactId ?? 'none')." {$sum->account_id}";
            $totals[$key] ??= ['contact_id' => $contactId, 'account_id' => (int) $sum->account_id, 'amount' => Money::zero()];
            $totals[$key]['amount'] = $totals[$key]['amount']->plus(self::counted((string) $sum->kind, $sum->total));
        }

        foreach (BillMoney::totals($filter) as ['contact_id' => $contactId, 'account_id' => $accountId, 'amount' => $amount]) {
            $totals["{$contactId} {$accountId}"] ??= ['contact_id' => $contactId, 'account_id' => $accountId, 'amount' => Money::zero()];
            $totals["{$contactId} {$accountId}"]['amount'] = $totals["{$contactId} {$accountId}"]['amount']->plus($amount);
        }

        return array_values($totals);
    }

    /** What a filter's documents come to, void ones left out. */
    public static function total(ExpenseFilter $filter): Money
    {
        return Money::sum(array_column(self::totals($filter), 'amount'));
    }

    /**
     * What the lines of a filter's documents come to on each account, void
     * documents left out, by account id: every line of each document, also
     * those on another account than the one the filter asks for.
     *
     * @return array<int, Money>
     */
    public static function lineTotals(ExpenseFilter $filter): array
    {
        $totals = [];

        $sums = self::matching($filter)->whereNull('voids.id')
            ->join('expense_lines', 'expense_lines.expense_id', '=', 'expenses.id')
            ->groupBy('expense_lines.account_id', 'expenses.kind')
            ->select('expense_lines.account_id', 'expenses.kind', DB::raw('SUM(expense_lines.amount_minor) AS total'))
            ->get();

        foreach ($sums as $sum) {
            $totals[(int) $sum->account_id] = ($totals[(int) $sum->account_id] ?? Money::zero())->plus(self::counted((string) $sum->kind, $sum->total));
        }

        return $totals;
    }

    /** An amount as the readings count it: a refund's turned around. */
    public static function counted(string $kind, int|string $minor): Money
    {
        $amount = Money::ofMinor((string) $minor);

        return $kind === Expense::KIND_VENDOR_REFUND ? $amount->negated() : $amount;
    }
}
