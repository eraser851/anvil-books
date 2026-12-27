<?php

namespace Tests\Support;

use App\Expenses\CardAccounts;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\MoneyOut;
use App\Expenses\PaidToVendors;
use App\Expenses\ReceiptsCheck;
use App\Expenses\ReceiptStore;
use App\Expenses\TransferList;
use App\Expenses\VendorRefunds;
use App\Invoicing\DocumentsCheck;
use App\Invoicing\SalesTaxSummary;
use App\Ledger\Dates;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\Transfer;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;

/**
 * The expenses plan's "Done when" invariants, checked on the books
 * MakesRandomExpenses makes against its own model of what it recorded
 * ($expDocuments), with plain queries and arithmetic of their own. A service
 * is asked only where the check is that it agrees with these figures (the
 * readings, the sales tax summary, the documents check, the ledger's
 * reports):
 *
 *  - every document posts exactly its lines, the money account first, the
 *    vendor on every line; every void turns exactly those around, on its
 *    date; and no entry of these four sources is without its document;
 *  - every bank and card account moves, on every day, by exactly its
 *    documents: these, invoicing's payments and refunds and their voids, and
 *    the journal entries and the opening entry named;
 *  - every account of the chart holds, on every month end and now, what all
 *    other entries put there and the documents that are not void by then: a
 *    void leaves the books as if the document had never been;
 *  - sales tax payable is, on every month end, the tax charged by invoices and
 *    credit notes less the tax paid over, and the summary says the same;
 *  - every receipt's stored bytes match its SHA-256, no stored picture says
 *    where it was taken, and a PDF is stored as it came;
 *  - the readings say what the model does: the list by random filters, the
 *    year totals, money out, what each card is owed, the transfers, and what
 *    is left to refund;
 *  - and the ledger's own invariants hold (ChecksLedgerInvariants), the trial
 *    balance among them.
 */
trait ChecksExpensesInvariants
{
    /** @var array<string, array<string, mixed>> what was recorded, by "expense 3" or "transfer 1", in the order it was */
    private array $expDocuments = [];

    private const EXPENSES_SOURCES = [Expense::KIND_EXPENSE, Expense::KIND_VENDOR_REFUND, Expense::KIND_SALES_TAX_PAYMENT, Transfer::DOCUMENT_TYPE];

    protected function assertTheExpensesInvariantsHold(string $context): void
    {
        $ends = $this->monthEndsReached();
        $this->assertEveryDocumentPostsItsLines($context);
        $this->assertMoneyMovesByItsDocuments($context);
        $this->assertEveryBalanceIsTheModels([...$ends, '2099-12-31'], $context);
        $this->assertSalesTaxPayableIsTheSummary($ends, $context);
        $this->assertReceiptsAreWhole($context);
        $this->assertTheReadingsAgree($context);
        $this->assertTheLedgerInvariantsHold(array_slice($ends, -2), $context);
    }

    // ---- The model ---------------------------------------------------------------------------------------

    /**
     * What a document posts: account and amount (plus a debit), and the line's memo, the money account first.
     *
     * @return list<array{0: int, 1: int, 2: string|null}>
     */
    private static function postingOf(array $document): array
    {
        $sign = $document['kind'] === Expense::KIND_VENDOR_REFUND ? -1 : 1;

        return [[$document['account'], -$sign * $document['amount'], null], ...array_map(static fn (array $line): array => [$line[0], $sign * $line[1], $line[2]], $document['lines'])];
    }

    /** @return array<string, array<string, mixed>> the documents not void, of a kind or of any */
    private function standing(?string $kind = null): array
    {
        return array_filter($this->expDocuments, static fn (array $d): bool => $d['void'] === null && ($kind === null || $d['kind'] === $kind));
    }

    /** @return array<string, array<string, mixed>> the refunds that name an expense and are not void */
    private function refundsOf(array $document): array
    {
        return $document['kind'] !== Expense::KIND_EXPENSE ? [] : array_filter($this->standing(Expense::KIND_VENDOR_REFUND), static fn (array $refund): bool => $refund['refunds'] === $document['id']);
    }

    private function leftOf(array $expense): int
    {
        return $expense['amount'] - array_sum(array_column($this->refundsOf($expense), 'amount'));
    }

    /** The latest date a refund that names the expense was voided on. */
    private function lastRefundVoidOf(array $document): ?string
    {
        $dates = $document['kind'] !== Expense::KIND_EXPENSE ? [] : array_column(array_filter($this->expDocuments, static fn (array $refund): bool => $refund['refunds'] === $document['id'] && $refund['void'] !== null), 'void');

        return $dates === [] ? null : max($dates);
    }

    /** @return array<int, array<string, mixed>> */
    private static function receiptsStanding(array $document): array
    {
        return array_filter($document['receipts'], static fn (array $receipt): bool => $receipt['standing']);
    }

    /** Tax charged on or before a day by invoices and credit notes that are not void by then, from their rows. */
    private function taxChargedBy(string $day): int
    {
        $sum = static fn (string $table, string $date, string $type): int => (int) DB::table($table)
            ->whereNotNull('entry_id')->where($date, '<=', $day)
            ->whereNotIn('id', DB::table('voids')->where('document_type', $type)->where('void_date', '<=', $day)->select('document_id'))
            ->sum('tax_minor');

        return $sum('invoices', 'issue_date', 'invoice') - $sum('credit_notes', 'credit_date', 'credit_note');
    }

    /** What sales tax payable holds on a day: charged, less paid over by the model's payments. */
    private function taxHeldOn(string $day): int
    {
        return $this->taxChargedBy($day) - $this->taxPaidOver('0001-01-01', $day);
    }

    /** Tax paid over by the payments dated in a range, less that of the voids dated in it. */
    private function taxPaidOver(string $from, string $to): int
    {
        $paid = 0;

        foreach ($this->expDocuments as $d) {
            $over = $d['form']['tax_paid_over_minor'] ?? 0;
            $paid += $d['date'] >= $from && $d['date'] <= $to ? $over : 0;
            $paid -= $d['void'] !== null && $d['void'] >= $from && $d['void'] <= $to ? $over : 0;
        }

        return $paid;
    }

    /** @return array<int, int> every account's balance on a day, from the ledger's lines */
    private function ledgerBalances(string $day): array
    {
        return DB::table('ledger_lines')->where('entry_date', '<=', $day)->groupBy('account_id')->select('account_id', DB::raw('SUM(amount_minor) AS total'))
            ->pluck('total', 'account_id')->map(static fn (mixed $total): int => (int) $total)->all();
    }

    /** @return list<string> every month end from the first month of the books to the last with anything in it */
    private function monthEndsReached(): array
    {
        $ends = [];
        $last = Dates::plain((string) DB::table('ledger_entries')->max('entry_date'));

        for ($end = Dates::monthEnd(Dates::plain((string) DB::table('ledger_entries')->min('entry_date'))); $end <= Dates::monthEnd($last); $end = Dates::monthEnd(Dates::addDays($end, 1))) {
            $ends[] = $end;
        }

        return $ends;
    }

    // ---- The invariants --------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d a document just recorded: its row and its lines are the form's */
    private function assertTheRowSaysWhatTheFormDid(array $d): void
    {
        $row = (array) DB::table($d['type'] === Transfer::DOCUMENT_TYPE ? 'transfers' : 'expenses')->where('id', $d['id'])->first();
        $form = $d['form'];
        $say = "{$d['kind']} {$d['id']} says what its form did";
        $this->assertSame([$d['amount'], $form['reference'], $form['memo']], [(int) $row['amount_minor'], $row['reference'], $row['memo']], $this->invoicingContext($say));

        if ($d['type'] === Transfer::DOCUMENT_TYPE) {
            $this->assertSame([$d['date'], $d['account'], $form['to_account_id']], [Dates::plain((string) $row['transfer_date']), (int) $row['from_account_id'], (int) $row['to_account_id']], $this->invoicingContext($say));

            return;
        }

        $int = static fn (mixed $id): ?int => $id === null ? null : (int) $id;
        $this->assertSame(
            [$d['kind'], $d['date'], $d['contact'], $d['account'], $form['method'], $d['refunds'], $d['copied_from']],
            [$row['kind'], Dates::plain((string) $row['expense_date']), $int($row['contact_id']), (int) $row['account_id'], $row['method'], $int($row['refunds_expense_id']), $int($row['copied_from_expense_id'])],
            $this->invoicingContext($say),
        );
        $lines = DB::table('expense_lines')->where('expense_id', $d['id'])->orderBy('line_no')->get()->map(static fn (object $line): array => [(int) $line->account_id, (int) $line->amount_minor, $line->memo])->all();
        $this->assertSame($d['lines'], $lines, $this->invoicingContext("{$say}, line by line"));
        $this->assertSame($d['amount'], array_sum(array_column($lines, 1)), $this->invoicingContext('the lines add up to the amount'));
        $this->assertTrue($d['contact'] === null || (bool) DB::table('contacts')->where('id', $d['contact'])->value('is_vendor'), $this->invoicingContext('whoever is paid is a vendor'));
    }

    private function assertEveryDocumentPostsItsLines(string $context): void
    {
        $entries = DB::table('ledger_entries')->orderBy('id')->get(['id', 'entry_date', 'source_type', 'source_id', 'reverses_entry_id'])->keyBy('id');
        $lines = DB::table('ledger_lines')->orderBy('entry_id')->orderBy('line_no')->get(['entry_id', 'account_id', 'amount_minor', 'contact_id', 'memo'])->groupBy('entry_id');
        $posted = static fn (int $entry): array => ($lines[$entry] ?? collect())->map(static fn (object $line): array => [(int) $line->account_id, (int) $line->amount_minor, $line->contact_id === null ? null : (int) $line->contact_id, $line->memo])->all();
        $reversals = $entries->whereNotNull('reverses_entry_id')->keyBy('reverses_entry_id');
        $voids = DB::table('voids')->whereIn('document_type', [Expense::DOCUMENT_TYPE, Transfer::DOCUMENT_TYPE])->count();

        foreach ($this->expDocuments as $name => $d) {
            $entry = $entries[$d['entry']];
            $want = array_map(static fn (array $line): array => [$line[0], $line[1], $d['contact'], $line[2]], self::postingOf($d));
            $this->assertSame([$d['kind'], $d['id'], $d['date']], [$entry->source_type, (int) $entry->source_id, Dates::plain((string) $entry->entry_date)], "invariant posts-its-lines: {$name}'s entry names it {$context}");
            $this->assertSame($want, $posted($d['entry']), "invariant posts-its-lines: {$name} posts exactly its lines {$context}");

            $reversal = $reversals[$d['entry']] ?? null;
            $this->assertSame($d['void'], $reversal === null ? null : Dates::plain((string) $reversal->entry_date), "invariant posts-its-lines: {$name} is reversed by its void, on the void's date, or not at all {$context}");

            if ($reversal !== null) {
                $turned = array_map(static fn (array $line): array => [$line[0], -$line[1], $line[2]], $want);
                $this->assertSame($turned, array_map(static fn (array $line): array => array_slice($line, 0, 3), $posted((int) $reversal->id)), "invariant posts-its-lines: the void of {$name} turns its lines around {$context}");
            }
        }

        $this->assertSame(count($this->expDocuments), $entries->whereIn('source_type', self::EXPENSES_SOURCES)->count(), "invariant posts-its-lines: no entry of these sources without its document {$context}");
        $this->assertSame(count($this->expDocuments) - count($this->standing()), $voids, "invariant posts-its-lines: a row of voids for each void {$context}");
        $this->assertSame(count($this->expDocuments), DB::table('expenses')->count() + DB::table('transfers')->count(), "invariant posts-its-lines: no document but those recorded {$context}");
    }

    private function assertMoneyMovesByItsDocuments(string $context): void
    {
        $money = LedgerAccount::query()->whereIn('subtype', ['bank', 'credit_card'])->pluck('id')->all();
        $moves = [];
        $move = static function (int $account, string $day, int $amount) use (&$moves, $money): void {
            if (in_array($account, $money, true)) {
                $moves[$account][$day] = ($moves[$account][$day] ?? 0) + $amount;
            }
        };

        foreach ($this->expDocuments as $d) {
            foreach (self::postingOf($d) as [$account, $amount]) {
                $move($account, $d['date'], $amount);

                if ($d['void'] !== null) {
                    $move($account, $d['void'], -$amount);
                }
            }
        }

        foreach ([['customer_payments', 'payment_date', 'customer_payment', 1], ['customer_refunds', 'refund_date', 'customer_refund', -1]] as [$table, $date, $type, $sign]) {
            $voids = DB::table('voids')->where('document_type', $type)->pluck('void_date', 'document_id')->all();

            foreach (DB::table($table)->get(['id', $date, 'account_id', 'amount_minor']) as $row) {
                $move((int) $row->account_id, Dates::plain((string) $row->{$date}), $sign * (int) $row->amount_minor);

                if (isset($voids[$row->id])) {
                    $move((int) $row->account_id, Dates::plain((string) $voids[$row->id]), -$sign * (int) $row->amount_minor);
                }
            }
        }

        foreach ($this->moneyMovedByOtherDocuments() as [$account, $day, $amount]) {
            $move($account, $day, $amount);
        }

        // The journal entries the generator posts, and the opening entry: named by their source, so nothing else can hide among them.
        foreach (DB::table('ledger_lines')->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')->whereIn('ledger_entries.source_type', ['generated', 'opening'])->get(['ledger_lines.account_id', 'ledger_lines.entry_date', 'ledger_lines.amount_minor']) as $line) {
            $move((int) $line->account_id, Dates::plain((string) $line->entry_date), (int) $line->amount_minor);
        }

        $ledger = [];

        foreach (DB::table('ledger_lines')->whereIn('account_id', $money)->get(['account_id', 'entry_date', 'amount_minor']) as $line) {
            $day = Dates::plain((string) $line->entry_date);
            $ledger[(int) $line->account_id][$day] = ($ledger[(int) $line->account_id][$day] ?? 0) + (int) $line->amount_minor;
        }

        foreach ($money as $account) {
            $this->assertEquals(array_filter($moves[$account] ?? []), array_filter($ledger[$account] ?? []), "invariant money-moves-by-documents: account {$account} moves each day by exactly its documents {$context}");
        }
    }

    /** @return list<array{0: int, 1: string, 2: int}> account, day, amount: what documents that are not here move; the books with a bank add deposits and returns */
    private function moneyMovedByOtherDocuments(): array
    {
        return [];
    }

    /**
     * The documents of other kinds that the expenses list, money out and what was paid to vendors count too, each as the
     * model keeps an expense, with no lines: the books with bills add payments of bills and refunds of a vendor's credit.
     *
     * @return array<string, array<string, mixed>>
     */
    private function paidByOtherDocuments(): array
    {
        return [];
    }

    /** @return array<string, array<string, mixed>> the documents of other kinds that hold receipts, as the model keeps an expense's; the books with bills add bills and vendors' credits */
    private function otherDocumentsWithReceipts(): array
    {
        return [];
    }

    /** @param list<string> $days */
    private function assertEveryBalanceIsTheModels(array $days, string $context): void
    {
        $entries = array_column($this->expDocuments, 'entry');
        $ours = [...$entries, ...DB::table('ledger_entries')->whereNotNull('reverses_entry_id')->get(['id', 'reverses_entry_id'])->filter(static fn (object $entry): bool => in_array((int) $entry->reverses_entry_id, $entries, true))->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all()];
        $ours = array_flip($ours);
        $others = [];
        $all = [];

        foreach (DB::table('ledger_lines')->get(['entry_id', 'account_id', 'entry_date', 'amount_minor']) as $line) {
            $row = [Dates::plain((string) $line->entry_date), (int) $line->account_id, (int) $line->amount_minor];
            $all[] = $row;

            if (! isset($ours[(int) $line->entry_id])) {
                $others[] = $row;
            }
        }

        $on = static function (array $rows, string $day): array {
            $balances = [];

            foreach ($rows as [$date, $account, $amount]) {
                if ($date <= $day) {
                    $balances[$account] = ($balances[$account] ?? 0) + $amount;
                }
            }

            return $balances;
        };

        foreach ($days as $day) {
            $want = $on($others, $day);

            foreach ($this->expDocuments as $d) {
                if ($d['date'] <= $day && ($d['void'] === null || $d['void'] > $day)) {
                    foreach (self::postingOf($d) as [$account, $amount]) {
                        $want[$account] = ($want[$account] ?? 0) + $amount;
                    }
                }
            }

            $this->assertEquals(array_filter($want), array_filter($on($all, $day)), "invariant voids-restore: on {$day} every account holds what the documents not void by then put there {$context}");
        }
    }

    /** @param list<string> $ends */
    private function assertSalesTaxPayableIsTheSummary(array $ends, string $context): void
    {
        $account = (int) LedgerAccount::query()->where('role', 'sales_tax_payable')->value('id');
        $from = substr($ends[0], 0, 8).'01';

        foreach ($ends as $end) {
            $held = $this->taxHeldOn($end);
            $this->assertSame($held, -($this->ledgerBalances($end)[$account] ?? 0), "invariant tax-payable-is-the-summary: on {$end} the account holds the tax charged less the tax paid over {$context}");
        }

        // The whole of the books, and the last month alone.
        foreach (array_unique([$from, substr(end($ends), 0, 8).'01']) as $start) {
            $summary = app(SalesTaxSummary::class)->between($start, end($ends));
            $this->assertSame(
                [$this->taxHeldOn(end($ends)), $this->taxPaidOver($start, end($ends)), 0, 0, true],
                [$summary['balance'], $summary['paid_over_total'], $summary['difference'], $summary['account_moved_by_other_entries'], $summary['agrees']],
                "invariant tax-payable-is-the-summary: the summary from {$start} says the same {$context}",
            );
        }
    }

    private function assertReceiptsAreWhole(string $context): void
    {
        $rows = DB::table('receipts')->leftJoin('receipt_removals', 'receipt_removals.receipt_id', '=', 'receipts.id')->orderBy('receipts.id')
            ->get(['receipts.id', 'receipts.document_type', 'receipts.document_id', 'receipts.sha256', 'receipts.media_type', 'receipts.size_bytes', 'receipt_removals.id as removal']);
        $count = 0;
        $documents = $this->expDocuments + $this->otherDocumentsWithReceipts();

        foreach ($rows as $row) {
            $model = $documents["{$row->document_type} {$row->document_id}"]['receipts'][(int) $row->id] ?? null;
            $this->assertNotNull($model, "invariant receipts-whole: receipt {$row->id} is one that was given {$context}");
            $this->assertSame($model['standing'], $row->removal === null, "invariant receipts-whole: receipt {$row->id} is on its document or taken off {$context}");
            $bytes = (string) file_get_contents(ReceiptStore::store()->path((string) $row->sha256));
            $this->assertSame([(string) $row->sha256, (int) $row->size_bytes], [hash('sha256', $bytes), strlen($bytes)], "invariant receipts-whole: receipt {$row->id}'s stored bytes match its SHA-256 {$context}");
            $this->assertStringNotContainsString(self::PLACE, $bytes, "invariant receipts-whole: receipt {$row->id} does not say where it was taken {$context}");
            $this->assertSame($row->media_type === 'application/pdf', $bytes === $model['file']['bytes'], "invariant receipts-whole: a PDF is stored as it came, a picture drawn again {$context}");
            $count++;
        }

        $this->assertSame(array_sum(array_map(static fn (array $d): int => count($d['receipts']), $documents)), $count, "invariant receipts-whole: every receipt given is there {$context}");
        $this->assertSame([[], [], [], []], [app(ReceiptsCheck::class)->run(), app(ReceiptsCheck::class)->unused(), app(DocumentsCheck::class)->run(), app(DocumentsCheck::class)->unused()], "invariant receipts-whole: anvil:documents:check finds nothing {$context}");
    }

    private function assertTheReadingsAgree(string $context): void
    {
        $counted = static fn (array $d): int => in_array($d['kind'], [Expense::KIND_VENDOR_REFUND, VendorCreditRefund::DOCUMENT_TYPE], true) ? -$d['amount'] : $d['amount'];
        $expenses = array_filter($this->expDocuments, static fn (array $d): bool => $d['type'] === Expense::DOCUMENT_TYPE) + $this->paidByOtherDocuments();
        $all = array_filter($expenses, static fn (array $d): bool => $d['void'] === null);
        $days = array_column($expenses, 'date') ?: [$this->genToday];
        $in = static fn (array $documents, string $from, string $to): array => array_filter($documents, static fn (array $d): bool => $d['date'] >= $from && $d['date'] <= $to);

        // The list, by a few filters drawn at random, each alone or with others.
        for ($n = 0; $n < 4; $n++) {
            $ends = [$this->oneOfThese($days), $this->oneOfThese($days)];
            sort($ends);
            $filter = new ExpenseFilter(
                $n === 0 ? null : ($this->chanceOf(60) ? $ends[0] : null),
                $n === 0 ? null : ($this->chanceOf(60) ? $ends[1] : null),
                $this->chanceOf(25) ? $this->oneOfThese($this->expVendors) : null,
                $this->chanceOf(25) ? $this->oneOfThese($this->expLineAccounts) : null,
                $this->chanceOf(25) ? $this->oneOfThese($this->expCards) : null,
                $this->chanceOf(25) ? $this->oneOfThese(ExpenseFilter::KINDS) : null,
                $this->chanceOf(25),
                $this->chanceOf(50),
            );
            $taken = array_filter($expenses, static fn (array $d): bool => ($filter->from === null || $d['date'] >= $filter->from) && ($filter->to === null || $d['date'] <= $filter->to)
                && ($filter->contactId === null || $d['contact'] === $filter->contactId)
                && ($filter->lineAccountId === null || in_array($filter->lineAccountId, array_column($d['lines'], 0), true))
                && ($filter->moneyAccountId === null || $d['account'] === $filter->moneyAccountId)
                && ($filter->kind === null || $d['kind'] === $filter->kind)
                && (! $filter->noReceipt || ($d['type'] === Expense::DOCUMENT_TYPE && self::receiptsStanding($d) === [])));
            $stand = array_filter($taken, static fn (array $d): bool => $d['void'] === null);
            $listed = $filter->showVoids ? $taken : $stand;
            uasort($listed, static fn (array $a, array $b): int => [$b['date'], $b['entry']] <=> [$a['date'], $a['entry']]);
            $report = app(ExpenseList::class)->read($filter);
            $this->assertSame(
                [count($listed), count($taken) - count($stand), array_sum(array_map($counted, $stand)), array_map(static fn (array $d): array => [$d['kind'], $d['id']], array_values(array_slice($listed, 0, ExpenseList::PER_PAGE)))],
                [$report->count, $report->voids, $report->total->minor(), array_map(static fn (array $row): array => [$row['kind'], $row['id']], $report->rows)],
                'invariant readings-agree: the list by '.json_encode($filter)." {$context}",
            );
            $this->assertSame(array_map(static fn (array $d): int => count(self::receiptsStanding($d)), array_values(array_slice($listed, 0, ExpenseList::PER_PAGE))), array_column($report->rows, 'receipts'), "invariant readings-agree: the list's receipts {$context}");
        }

        // What was paid to each vendor in each year, by bank and by card.
        for ($year = (int) substr(min($days), 0, 4); $year <= (int) substr(max($days), 0, 4); $year++) {
            $want = [];

            foreach ($in($all, "{$year}-01-01", "{$year}-12-31") as $d) {
                $want[$d['contact'] ?? 0] ??= ['by_bank' => 0, 'by_card' => 0];
                $want[$d['contact'] ?? 0][in_array($d['account'], $this->expCards, true) ? 'by_card' : 'by_bank'] += $counted($d);
            }

            $got = [];

            foreach (app(PaidToVendors::class)->in($year)['rows'] as $row) {
                $got[$row['contact_id'] ?? 0] = ['by_bank' => $row['by_bank']->minor(), 'by_card' => $row['by_card']->minor()];
                $this->assertSame(array_sum($got[$row['contact_id'] ?? 0]), $row['total']->minor(), "invariant readings-agree: a vendor's two columns add up {$context}");
            }

            $this->assertEquals($want, $got, "invariant readings-agree: paid to vendors in {$year} {$context}");
        }

        // Money out by month, and what each card is owed, today and on a day with a document.
        foreach ([$this->genToday, $this->oneOfThese($days)] as $day) {
            $home = app(MoneyOut::class)->on($day);
            $month = substr($day, 0, 8).'01';
            $last = Dates::addDays($month, -1);
            $this->assertSame(
                [array_sum(array_map($counted, $in($all, $month, Dates::monthEnd($day)))), array_sum(array_map($counted, $in($all, substr($last, 0, 8).'01', $last)))],
                [$home['this_month']['total']->minor(), $home['last_month']['total']->minor()],
                "invariant readings-agree: money out in the month of {$day} and the one before {$context}",
            );

            foreach ($home['cards'] as $card) {
                $owed = 0;

                foreach ($this->moneyMovedByOtherDocuments() as [$account, $date, $amount]) {
                    $owed -= $account === $card['account']->id && $date <= $day ? $amount : 0;
                }

                // Nothing but these documents moves a card.
                foreach ($this->expDocuments as $d) {
                    foreach ($d['date'] <= $day && ($d['void'] === null || $d['void'] > $day) ? self::postingOf($d) : [] as [$account, $amount]) {
                        $owed -= $account === $card['account']->id ? $amount : 0;
                    }
                }

                $this->assertSame([$owed, $owed], [$card['owed']->minor(), app(CardAccounts::class)->owed($card['account'], $day)->minor()], "invariant readings-agree: what {$card['account']->name} is owed on {$day} {$context}");
            }

            $this->assertCount(count($this->expCards), $home['cards']);
        }

        $transfers = $this->standing(Transfer::DOCUMENT_TYPE);
        $this->assertSame(count($transfers), app(TransferList::class)->read()['count'], "invariant readings-agree: the transfers listed {$context}");

        foreach ($this->standing(Expense::KIND_EXPENSE) as $name => $expense) {
            if ($this->refundsOf($expense) !== [] || $this->lastRefundVoidOf($expense) !== null) {
                $this->assertSame($this->leftOf($expense), app(VendorRefunds::class)->leftToRefund(Expense::query()->findOrFail($expense['id'])), "invariant readings-agree: what is left of {$name} to refund {$context}");
            }
        }
    }
}
