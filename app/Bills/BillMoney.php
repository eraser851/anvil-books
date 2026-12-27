<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Expenses\ExpenseFilter;
use App\Ledger\Dates;
use App\Models\BillPayment;
use App\Models\VendorCreditRefund;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The documents of bills that move money, for the readings of money out that
 * App\Expenses\ExpenseRows adds up (the expenses list, its CSV, the year
 * totals, a vendor's figures and Home):
 *
 *  - a payment of bills counts whole, on the day it was paid, whatever it
 *    settled or left as a credit; a refund of a vendor's credit counts as a
 *    minus, as a vendor refund does (ruled December 26, 2026);
 *  - a void one counts nothing, whatever the date of its void;
 *  - a bill, a vendor's credit and putting a credit on a bill move no money,
 *    and are never counted.
 *
 * Neither has lines, so neither has an account of its own beside the bank or
 * card account: the accounts are on the bills. Neither takes a receipt: the
 * bill does. So a filter by a line's account, or for documents with no
 * receipt, takes none of them.
 */
final class BillMoney
{
    /** What each kind is called where another document has its account. */
    public const WORDS = [BillPayment::DOCUMENT_TYPE => 'Payment of bills', VendorCreditRefund::DOCUMENT_TYPE => 'Vendor credit refunded'];

    /** Each kind's table and the column of its date. */
    private const TABLES = [BillPayment::DOCUMENT_TYPE => ['bill_payments', 'payment_date'], VendorCreditRefund::DOCUMENT_TYPE => ['vendor_credit_refunds', 'refund_date']];

    /** Whether a kind of App\Expenses\ExpenseFilter is one of these. */
    public static function isKind(string $kind): bool
    {
        return isset(self::TABLES[$kind]);
    }

    /** Whether any is recorded. */
    public static function exists(): bool
    {
        return BillPayment::query()->exists() || VendorCreditRefund::query()->exists();
    }

    /** The latest date of any, or null. */
    public static function lastDate(): ?string
    {
        return max(array_map(static fn (array $of): ?string => DB::table($of[0])->max($of[1]), array_values(self::TABLES)));
    }

    /**
     * The documents a filter takes, void ones included, by kind: a query of each table, as "money", with its void ("voids"). A kind it takes none of is left out.
     *
     * @return array<string, Builder>
     */
    public static function matching(ExpenseFilter $filter): array
    {
        $queries = [];

        foreach ($filter->lineAccountId !== null || $filter->noReceipt ? [] : self::TABLES as $kind => [$table, $date]) {
            if ($filter->kind !== null && $filter->kind !== $kind) {
                continue;
            }

            $queries[$kind] = DB::table("{$table} as money")
                ->leftJoin('voids', static function ($join) use ($kind): void {
                    $join->on('voids.document_id', '=', 'money.id')->where('voids.document_type', '=', $kind);
                })
                ->when($filter->from !== null, static fn (Builder $query) => $query->where("money.{$date}", '>=', $filter->from))
                ->when($filter->to !== null, static fn (Builder $query) => $query->where("money.{$date}", '<=', $filter->to))
                ->when($filter->contactId !== null, static fn (Builder $query) => $query->where('money.contact_id', $filter->contactId))
                ->when($filter->moneyAccountId !== null, static fn (Builder $query) => $query->where('money.account_id', $filter->moneyAccountId));
        }

        return $queries;
    }

    /** The documents a filter lists: those it takes, void ones only when it shows them. @return array<string, Builder> by kind */
    public static function listed(ExpenseFilter $filter): array
    {
        return array_map(static fn (Builder $query): Builder => $filter->showVoids ? $query : $query->whereNull('voids.id'), self::matching($filter));
    }

    /**
     * The documents a filter lists, whole.
     *
     * @param  list<int>|null  $ids  only these of the kind; every one when left out
     * @return list<array{id: int, label: string, kind: string, date: string, method: string, reference: string|null, memo: string|null, contact_id: int, account_id: int, entry_id: int, amount: Money, void_date: string|null}>
     */
    public static function documents(ExpenseFilter $filter, ?array $ids = null): array
    {
        $documents = [];

        foreach (self::listed($filter) as $kind => $query) {
            $date = self::TABLES[$kind][1];
            $columns = ['money.id', "money.{$date} as document_date", 'money.method', 'money.reference', 'money.memo', 'money.contact_id', 'money.account_id', 'money.entry_id', 'money.amount_minor', 'voids.void_date'];

            foreach ($query->when($ids !== null, static fn (Builder $query) => $query->whereIn('money.id', $ids))->orderBy("money.{$date}")->orderBy('money.id')->get($columns) as $row) {
                $documents[] = [
                    'id' => (int) $row->id,
                    'label' => ($kind === BillPayment::DOCUMENT_TYPE ? new BillPayment(['id' => (int) $row->id]) : new VendorCreditRefund(['id' => (int) $row->id]))->label(),
                    'kind' => $kind,
                    'date' => Dates::plain((string) $row->document_date),
                    'method' => (string) $row->method,
                    'reference' => $row->reference,
                    'memo' => $row->memo,
                    'contact_id' => (int) $row->contact_id,
                    'account_id' => (int) $row->account_id,
                    'entry_id' => (int) $row->entry_id,
                    'amount' => self::counted($kind, $row->amount_minor),
                    'void_date' => $row->void_date === null ? null : Dates::plain((string) $row->void_date),
                ];
            }
        }

        return $documents;
    }

    /**
     * What a filter's documents come to, void ones left out, by kind, vendor and bank or card account; a refund as a minus.
     *
     * @return list<array{kind: string, contact_id: int, account_id: int, amount: Money}>
     */
    public static function totals(ExpenseFilter $filter): array
    {
        $totals = [];

        foreach (self::matching($filter) as $kind => $query) {
            $sums = $query->whereNull('voids.id')->groupBy('money.contact_id', 'money.account_id')
                ->select('money.contact_id', 'money.account_id', DB::raw('SUM(money.amount_minor) AS total'))->get();

            foreach ($sums as $sum) {
                $totals[] = ['kind' => $kind, 'contact_id' => (int) $sum->contact_id, 'account_id' => (int) $sum->account_id, 'amount' => self::counted($kind, $sum->total)];
            }
        }

        return $totals;
    }

    private static function counted(string $kind, int|string $minor): Money
    {
        $amount = Money::ofMinor((string) $minor);

        return $kind === VendorCreditRefund::DOCUMENT_TYPE ? $amount->negated() : $amount;
    }
}
