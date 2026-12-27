<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Bills\BillMoney;
use App\Csv\CsvWriter;
use App\Ledger\Dates;
use App\Ledger\Reports\Earnings;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\VendorCreditRefund;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The expenses list and its CSV (the expenses plan's section J): expenses,
 * vendor refunds and sales tax payments, as they stand now, by any of the
 * filters (ExpenseFilter). With bills (the bills plan's section G) payments of
 * bills, and refunds of vendors' credits as a minus, are among them, marked as
 * such in place of an account (App\Bills\BillMoney), so the total is all the
 * money that left. A bill is never listed: it is not money out until it is
 * paid.
 *
 * The list is newest first, PER_PAGE to a page; its totals are of every
 * document the filter takes, not of the page. A refund is a minus. A void
 * document is left out; shown when asked for, it has its void's date and
 * still counts nothing. A document split across accounts is listed whole when
 * any line is on the account asked for, so the report has both totals: of the
 * documents, and of their lines on that account.
 *
 * The CSV has one row for every line of every document listed, oldest first,
 * a refund's lines as a minus. A void document, when shown, keeps its amounts
 * there, with its void's date beside them: leave out the rows with a void
 * date to have the list's total. A payment of bills, or a refund of a vendor's
 * credit, is one row with no account code, no receipt count and its own memo.
 */
final class ExpenseList
{
    public const PER_PAGE = 50;

    public const CSV_HEADER = ['Date', 'Id', 'Kind', 'Reference', 'Vendor', 'Paid from', 'Account code', 'Account name', 'Line amount', 'Line memo', 'Receipt count', 'Void date'];

    private const COLUMNS = ['expenses.id', 'expenses.kind', 'expenses.expense_date', 'expenses.method', 'expenses.reference', 'expenses.contact_id', 'expenses.account_id', 'expenses.amount_minor', 'voids.void_date'];

    private const DATES = [BillPayment::DOCUMENT_TYPE => 'money.payment_date', VendorCreditRefund::DOCUMENT_TYPE => 'money.refund_date'];

    /** A page of the list; one before the first or after the last is the first or the last. */
    public function read(ExpenseFilter $filter, int $page = 1): ExpenseListReport
    {
        $count = self::everyListed($filter)->count();
        $lastPage = max(1, (int) ceil($count / self::PER_PAGE));
        $page = min(max(1, $page), $lastPage);
        $accounts = Earnings::accounts();
        $totals = ExpenseRows::totals($filter);
        $lineTotals = ExpenseRows::lineTotals($filter);

        return new ExpenseListReport(
            $filter,
            self::documentsNamed(self::everyListed($filter)->orderByDesc('document_date')->orderByDesc('entry_id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get(), $accounts),
            $count,
            array_sum(array_map(static fn (Builder $query): int => $query->whereNotNull('voids.id')->count(), [ExpenseRows::matching($filter), ...array_values(BillMoney::matching($filter))])),
            Money::sum(array_column($totals, 'amount')),
            self::byVendor($totals),
            self::byAccount($lineTotals, $accounts),
            self::byKind($filter),
            self::byAccount(self::byMoneyAccount($totals), $accounts),
            $filter->lineAccountId === null ? null : ($lineTotals[$filter->lineAccountId] ?? Money::zero()),
            $page,
            $lastPage,
        );
    }

    /**
     * Every document a filter lists, oldest first, on no pages: for a vendor's page, whose dates keep it short.
     *
     * @return list<array{id: int, label: string, kind: string, date: string, method: string|null, reference: string|null, vendor_id: int|null, vendor: string|null, money_account: LedgerAccount, account: LedgerAccount|null, lines: int, account_words: string, amount: Money, receipts: int, void_date: string|null}>
     */
    public function documents(ExpenseFilter $filter): array
    {
        return self::documentsNamed(self::everyListed($filter)->orderBy('document_date')->orderBy('entry_id')->get(), Earnings::accounts());
    }

    /**
     * The void documents a filter takes that were voided after its last day, oldest first, whether or not it shows voids:
     * the ones a list's total leaves out while the ledger's figures for the same dates still hold them. Payments of bills are
     * not among them: neither one nor its void changes what an income statement says.
     *
     * @return list<array{id: int, label: string, kind: string, date: string, account: LedgerAccount|null, amount: Money, void_date: string, entry_id: int, entry: string}> and the other fields of documents(); entry is the void's reversal
     */
    public function voidedLater(ExpenseFilter $filter): array
    {
        if ($filter->to === null) {
            return [];
        }

        $rows = self::rows(ExpenseRows::matching($filter)->where('voids.void_date', '>', $filter->to)->orderBy('expenses.expense_date')->orderBy('expenses.id')->get(self::COLUMNS), Earnings::accounts());
        $entries = DB::table('voids')->join('ledger_entries', 'ledger_entries.id', '=', 'voids.reversal_entry_id')
            ->where('voids.document_type', Expense::DOCUMENT_TYPE)->whereIn('voids.document_id', array_column($rows, 'id'))
            ->get(['voids.document_id', 'ledger_entries.id', 'ledger_entries.number'])->keyBy('document_id');

        return array_map(static fn (array $row): array => $row + ['entry_id' => (int) $entries[$row['id']]->id, 'entry' => (string) $entries[$row['id']]->number], $rows);
    }

    /** One row per line. */
    public function csv(ExpenseFilter $filter): string
    {
        $csv = new CsvWriter(self::CSV_HEADER);
        $receipts = ExpenseRows::standingReceipts()->groupBy('receipts.document_id')
            ->select('receipts.document_id', DB::raw('COUNT(*) AS receipts'))->pluck('receipts', 'document_id')->all();

        $lines = ExpenseRows::listed($filter)
            ->join('expense_lines', 'expense_lines.expense_id', '=', 'expenses.id')
            ->join('ledger_accounts as line_account', 'line_account.id', '=', 'expense_lines.account_id')
            ->join('ledger_accounts as money_account', 'money_account.id', '=', 'expenses.account_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'expenses.contact_id')
            ->orderBy('expenses.expense_date')->orderBy('expenses.id')->orderBy('expense_lines.line_no')
            ->get([
                'expenses.id', 'expenses.kind', 'expenses.expense_date', 'expenses.entry_id', 'expenses.reference', 'contacts.name as vendor', 'money_account.code as money_code', 'money_account.name as money_name',
                'line_account.code', 'line_account.name', 'expense_lines.amount_minor', 'expense_lines.memo', 'voids.void_date',
            ]);

        $rows = [];

        foreach ($lines as $line) {
            $rows[] = [[Dates::plain((string) $line->expense_date), (int) $line->entry_id], [
                Dates::plain((string) $line->expense_date),
                self::label((int) $line->id, (string) $line->kind),
                (string) $line->kind,
                $line->reference,
                $line->vendor,
                "{$line->money_code} {$line->money_name}",
                (string) $line->code,
                (string) $line->name,
                ExpenseRows::counted((string) $line->kind, $line->amount_minor),
                $line->memo,
                (int) ($receipts[$line->id] ?? 0),
                $line->void_date === null ? null : Dates::plain((string) $line->void_date),
            ]];
        }

        [$accounts, $names] = [Earnings::accounts(), null];

        foreach (BillMoney::documents($filter) as $money) {
            $names ??= Contact::query()->pluck('name', 'id')->all();
            $account = $accounts[$money['account_id']];
            $rows[] = [[$money['date'], $money['entry_id']], [
                $money['date'], $money['label'], $money['kind'], $money['reference'], $names[$money['contact_id']], "{$account->code} {$account->name}",
                null, BillMoney::WORDS[$money['kind']], $money['amount'], $money['memo'], null, $money['void_date'],
            ]];
        }

        // A stable sort: the lines of a document keep their order.
        usort($rows, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        foreach ($rows as [, $row]) {
            $csv->row($row);
        }

        return $csv->contents();
    }

    /**
     * Every document a filter lists, of either table, each as its kind (empty for one of the expenses table), id, date
     * and entry: the entries' ids put those of one day in the order they were recorded, whichever table they are in.
     */
    private static function everyListed(ExpenseFilter $filter): Builder
    {
        $every = ExpenseRows::listed($filter)->select([DB::raw("'' as source"), 'expenses.id as id', 'expenses.expense_date as document_date', 'expenses.entry_id as entry_id']);

        foreach (BillMoney::listed($filter) as $kind => $query) {
            $every->unionAll($query->select([DB::raw("'{$kind}' as source"), 'money.id as id', self::DATES[$kind].' as document_date', 'money.entry_id as entry_id']));
        }

        return DB::query()->fromSub($every, 'documents');
    }

    /**
     * The documents everyListed() found, whole, in the order found.
     *
     * @param  Collection<int, \stdClass>  $found
     * @param  Collection<int, LedgerAccount>  $accounts  by id
     * @return list<array{id: int, label: string, kind: string, date: string, method: string|null, reference: string|null, vendor_id: int|null, vendor: string|null, money_account: LedgerAccount, account: LedgerAccount|null, lines: int, account_words: string, amount: Money, receipts: int, void_date: string|null}>
     */
    private static function documentsNamed(Collection $found, Collection $accounts): array
    {
        $whole = [];
        $every = new ExpenseFilter(showVoids: true);

        foreach ($found->groupBy('source') as $source => $of) {
            foreach ($of->pluck('id')->chunk(500) as $ids) {
                $ids = $ids->map(static fn (mixed $id): int => (int) $id)->values()->all();
                $rows = $source === ''
                    ? self::rows(ExpenseRows::matching($every)->whereIn('expenses.id', $ids)->get(self::COLUMNS), $accounts)
                    : self::moneyRows(BillMoney::documents(new ExpenseFilter(kind: (string) $source, showVoids: true), $ids), $accounts);

                foreach ($rows as $row) {
                    $whole["{$source} {$row['id']}"] = $row;
                }
            }
        }

        return $found->map(static fn (object $row): array => $whole["{$row->source} {$row->id}"])->values()->all();
    }

    /**
     * Payments of bills and refunds of vendors' credits as rows of the list: no lines and no account, and what each is in its place.
     *
     * @param  list<array{id: int, label: string, kind: string, date: string, method: string, reference: string|null, memo: string|null, contact_id: int, account_id: int, entry_id: int, amount: Money, void_date: string|null}>  $documents
     * @param  Collection<int, LedgerAccount>  $accounts  by id
     * @return list<array{id: int, label: string, kind: string, date: string, method: string|null, reference: string|null, vendor_id: int|null, vendor: string|null, money_account: LedgerAccount, account: LedgerAccount|null, lines: int, account_words: string, amount: Money, receipts: int, void_date: string|null}>
     */
    private static function moneyRows(array $documents, Collection $accounts): array
    {
        $names = Contact::query()->whereIn('id', array_values(array_unique(array_column($documents, 'contact_id'))))->pluck('name', 'id')->all();

        return array_map(static fn (array $document): array => [
            'id' => $document['id'],
            'label' => $document['label'],
            'kind' => $document['kind'],
            'date' => $document['date'],
            'method' => $document['method'],
            'reference' => $document['reference'],
            'vendor_id' => $document['contact_id'],
            'vendor' => (string) $names[$document['contact_id']],
            'money_account' => $accounts[$document['account_id']],
            'account' => null,
            'lines' => 0,
            'account_words' => BillMoney::WORDS[$document['kind']],
            'amount' => $document['amount'],
            'receipts' => 0,
            'void_date' => $document['void_date'],
        ], $documents);
    }

    /** @return array{bill_payments: Money, credits_refunded: Money} what the documents of bills come to, the second at zero or below */
    private static function byKind(ExpenseFilter $filter): array
    {
        $sums = [BillPayment::DOCUMENT_TYPE => Money::zero(), VendorCreditRefund::DOCUMENT_TYPE => Money::zero()];

        foreach (BillMoney::totals($filter) as $total) {
            $sums[$total['kind']] = $sums[$total['kind']]->plus($total['amount']);
        }

        return ['bill_payments' => $sums[BillPayment::DOCUMENT_TYPE], 'credits_refunded' => $sums[VendorCreditRefund::DOCUMENT_TYPE]];
    }

    /**
     * @param  Collection<int, \stdClass>  $found
     * @param  Collection<int, LedgerAccount>  $accounts  by id
     * @return list<array{id: int, label: string, kind: string, date: string, method: string|null, reference: string|null, vendor_id: int|null, vendor: string|null, money_account: LedgerAccount, account: LedgerAccount|null, lines: int, account_words: string, amount: Money, receipts: int, void_date: string|null}>
     */
    private static function rows(Collection $found, Collection $accounts): array
    {
        $names = $lines = $receipts = [];

        foreach ($found->chunk(500) as $chunk) {
            $names += Contact::query()->whereIn('id', $chunk->pluck('contact_id')->filter()->unique()->all())->pluck('name', 'id')->all();
            $lines += DB::table('expense_lines')->whereIn('expense_id', $chunk->pluck('id')->all())->orderBy('line_no')->get(['expense_id', 'account_id'])->groupBy('expense_id')->all();
            $receipts += ExpenseRows::standingReceipts()->whereIn('receipts.document_id', $chunk->pluck('id')->all())->groupBy('receipts.document_id')
                ->select('receipts.document_id', DB::raw('COUNT(*) AS receipts'))->pluck('receipts', 'document_id')->all();
        }

        return $found->map(static function (object $row) use ($accounts, $names, $lines, $receipts): array {
            $its = $lines[$row->id];
            $account = count($its) === 1 ? $accounts[(int) $its[0]->account_id] : null;

            return [
                'id' => (int) $row->id,
                'label' => self::label((int) $row->id, (string) $row->kind),
                'kind' => (string) $row->kind,
                'date' => Dates::plain((string) $row->expense_date),
                'method' => $row->method,
                'reference' => $row->reference,
                'vendor_id' => $row->contact_id === null ? null : (int) $row->contact_id,
                'vendor' => $row->contact_id === null ? null : (string) $names[$row->contact_id],
                'money_account' => $accounts[(int) $row->account_id],
                'account' => $account,
                'lines' => count($its),
                'account_words' => $account === null ? sprintf('Split, %d lines', count($its)) : "{$account->code} {$account->name}",
                'amount' => ExpenseRows::counted((string) $row->kind, $row->amount_minor),
                'receipts' => (int) ($receipts[$row->id] ?? 0),
                'void_date' => $row->void_date === null ? null : Dates::plain((string) $row->void_date),
            ];
        })->values()->all();
    }

    private static function label(int $id, string $kind): string
    {
        return (new Expense(['id' => $id, 'kind' => $kind]))->label();
    }

    /**
     * @param  list<array{contact_id: int|null, account_id: int, amount: Money}>  $totals
     * @return list<array{contact_id: int|null, vendor: string|null, amount: Money}> by name, the documents with no vendor last
     */
    private static function byVendor(array $totals): array
    {
        $sums = [];

        foreach ($totals as $total) {
            $key = $total['contact_id'] ?? 0;
            $sums[$key] = ($sums[$key] ?? Money::zero())->plus($total['amount']);
        }

        return array_map(static fn (array $vendor): array => $vendor + ['amount' => $sums[$vendor['contact_id'] ?? 0]], VendorReading::named(array_keys($sums)));
    }

    /**
     * @param  list<array{contact_id: int|null, account_id: int, amount: Money}>  $totals
     * @return array<int, Money> by bank or card account
     */
    private static function byMoneyAccount(array $totals): array
    {
        $sums = [];

        foreach ($totals as $total) {
            $sums[$total['account_id']] = ($sums[$total['account_id']] ?? Money::zero())->plus($total['amount']);
        }

        return $sums;
    }

    /**
     * @param  array<int, Money>  $sums  by account id
     * @param  Collection<int, LedgerAccount>  $accounts  by id, in the chart's order
     * @return list<array{account: LedgerAccount, amount: Money}> in the chart's order, one that comes to zero included
     */
    public static function byAccount(array $sums, Collection $accounts): array
    {
        return $accounts->filter(static fn (LedgerAccount $account): bool => isset($sums[$account->id]))
            ->map(static fn (LedgerAccount $account): array => ['account' => $account, 'amount' => $sums[$account->id]])->values()->all();
    }
}
