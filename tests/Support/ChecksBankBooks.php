<?php

namespace Tests\Support;

use App\Banking\BankCheck;
use App\Banking\StatementReading;
use App\Banking\UndepositedFunds;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Models\Reconciliation;
use Illuminate\Support\Facades\DB;

/**
 * The bank import plan's "Done when" invariants, checked on the whole of the
 * books MakesRandomBankBooks makes, with plain queries and arithmetic of their
 * own. A service is asked only where the check is that it agrees:
 *
 *  - every standing match agrees to the cent, each of its lines being the line
 *    it names, all of them on one account; no line, on either side, is in two;
 *    and every bank line in one counts;
 *  - an import has as many lines as it says, and its six counts add up;
 *  - every finished statement proves itself (R1): its closing balance is the
 *    bank start's and the lines since, and the books' balance less what was
 *    outstanding plus what straddled its end; every bank line up to its end is
 *    matched; and it reads, to the letter, as it did when it was finished;
 *  - undeposited funds hold on every date exactly the payments that waited
 *    that day; no payment is in two standing deposits; every void payment in a
 *    standing deposit has exactly one return, and nothing else has one (R14);
 *  - what is kept for good is never edited or deleted;
 *  - and the bank's checks and the ledger's find nothing.
 */
trait ChecksBankBooks
{
    /** The tables whose rows are written once and stay as they are. */
    private const KEPT_FOR_GOOD = ['bank_starts', 'bank_start_items', 'bank_start_removals', 'bank_imports', 'bank_import_removals', 'bank_lines', 'bank_matches', 'bank_match_lines', 'bank_match_removals',
        'deposits', 'deposit_lines', 'voids', 'reconciliations', 'reconciliation_undos', 'ledger_entries', 'ledger_lines'];

    /** @var array<int, string> each standing statement => its report as it was when it was finished */
    private array $bankReports = [];

    /** @var array<string, list<string>> each table's rows as they were last seen */
    private array $bankKept = [];

    /** The payments, deposits and voids undeposited funds were last checked with. */
    private ?string $bankFundsSeen = null;

    protected function assertTheBankInvariantsHold(string $context): void
    {
        $b = $this->bankRows();
        $this->assertStandingMatchesAgree($b, $context);
        $this->assertImportsHaveTheirLines($b, $context);
        $this->assertStatementsProveThemselves($b, $context);
        $this->assertUndepositedFundsAreTheirPayments($context);
        $this->assertNothingKeptWasChanged($context);
        $this->assertEquals([], app(BankCheck::class)->run(), "invariant bank-checks: they find nothing {$context}");
        $this->assertTheLedgerCheckPasses($context);
    }

    // ---- The rows ------------------------------------------------------------------------------------------

    /**
     * The bank's rows and the money lines they are about, read plainly.
     *
     * @return array<string, mixed>
     */
    private function bankRows(): array
    {
        $day = static fn (mixed $date): string => Dates::plain((string) $date);
        $int = static fn (mixed $id): ?int => $id === null ? null : (int) $id;
        $off = static fn (string $table, string $of): array => array_flip(DB::table($table)->pluck($of)->map(intval(...))->all());
        $b = ['starts' => [], 'lines' => [], 'imports' => [], 'matches' => [], 'held' => ['bank' => [], 'ledger' => [], 'item' => []], 'twice' => [], 'statements' => [], 'money' => [], 'entries' => [], 'items' => []];

        $gone = $off('bank_start_removals', 'bank_start_id');

        foreach (DB::table('bank_starts')->orderBy('id')->get() as $row) {
            if (! isset($gone[$row->id])) {
                $b['starts'][(int) $row->account_id] = ['id' => (int) $row->id, 'date' => $day($row->start_date), 'bank' => (int) $row->bank_minor, 'last_entry' => (int) $row->last_entry_id, 'items' => []];
            }
        }

        foreach (DB::table('ledger_entries')->orderBy('id')->get(['id', 'reverses_entry_id']) as $row) {
            $b['entries'][(int) $row->id] = ['reverses' => $int($row->reverses_entry_id), 'reversed_by' => null];

            if ($row->reverses_entry_id !== null) {
                $b['entries'][(int) $row->reverses_entry_id]['reversed_by'] = (int) $row->id;
            }
        }

        $money = DB::table('ledger_accounts')->whereIn('subtype', ['bank', 'credit_card'])->select('id');

        foreach (DB::table('ledger_lines')->whereIn('account_id', $money)->orderBy('id')->get(['id', 'entry_id', 'account_id', 'entry_date', 'amount_minor']) as $row) {
            $b['money'][(int) $row->id] = ['entry' => (int) $row->entry_id, 'account' => (int) $row->account_id, 'date' => $day($row->entry_date), 'amount' => (int) $row->amount_minor];
        }

        $accounts = array_column(array_map(static fn (array $start, int $account): array => [$start['id'], $account], $b['starts'], array_keys($b['starts'])), 1, 0);

        foreach (DB::table('bank_start_items')->orderBy('id')->get() as $row) {
            $line = $int($row->ledger_line_id);
            $item = ['line' => $line, 'amount' => (int) $row->amount_minor, 'date' => $line === null ? $day($row->old_date) : $b['money'][$line]['date']];
            $b['items'][(int) $row->id] = $item;

            if (isset($accounts[$row->bank_start_id])) {
                $b['starts'][$accounts[$row->bank_start_id]]['items'][(int) $row->id] = $item;
            }
        }

        $gone = $off('bank_import_removals', 'bank_import_id');

        foreach (DB::table('bank_imports')->orderBy('id')->get() as $row) {
            $b['imports'][(int) $row->id] = ['account' => (int) $row->account_id, 'off' => isset($gone[$row->id]), 'lines' => (int) $row->file_lines,
                'counts' => array_map(static fn (string $count): int => (int) $row->{$count}, ['new_count', 'already_here_count', 'looks_alike_count', 'before_start_count', 'reconciled_count', 'left_out_count'])];
        }

        foreach (DB::table('bank_lines')->orderBy('id')->get(['id', 'bank_import_id', 'account_id', 'line_date', 'amount_minor', 'description', 'fitid']) as $row) {
            $account = (int) $row->account_id;
            $b['lines'][(int) $row->id] = ['account' => $account, 'import' => (int) $row->bank_import_id, 'date' => $day($row->line_date), 'amount' => (int) $row->amount_minor, 'words' => (string) $row->description, 'id' => $row->fitid,
                'off' => isset($gone[$row->bank_import_id]), 'counts' => ! isset($gone[$row->bank_import_id]) && isset($b['starts'][$account]) && $day($row->line_date) > $b['starts'][$account]['date']];
        }

        $gone = $off('bank_match_removals', 'bank_match_id');

        foreach (DB::table('bank_matches')->orderBy('id')->get(['id', 'account_id']) as $row) {
            $b['matches'][(int) $row->id] = ['account' => (int) $row->account_id, 'off' => isset($gone[$row->id]), 'bank' => [], 'ledger' => [], 'item' => [], 'kept' => []];
        }

        foreach (DB::table('bank_match_lines')->orderBy('id')->get() as $row) {
            $match = (int) $row->bank_match_id;

            foreach (['bank' => 'bank_line_id', 'ledger' => 'ledger_line_id', 'item' => 'start_item_id'] as $side => $column) {
                if ($row->{$column} !== null) {
                    $id = (int) $row->{$column};
                    $b['matches'][$match][$side][] = $id;
                    $b['matches'][$match]['kept'][] = [$side, $id, (int) $row->amount_minor];

                    if (! $b['matches'][$match]['off']) {
                        $b['twice'] = [...$b['twice'], ...(isset($b['held'][$side][$id]) ? ["{$side} {$id}"] : [])];
                        $b['held'][$side][$id] = $match;
                    }
                }
            }
        }

        $gone = $off('reconciliation_undos', 'reconciliation_id');

        foreach (DB::table('reconciliations')->orderBy('end_date')->orderBy('id')->get() as $row) {
            if (! isset($gone[$row->id])) {
                $b['statements'][(int) $row->account_id][] = ['id' => (int) $row->id, 'end' => $day($row->end_date), 'closing' => (int) $row->closing_minor, 'books' => (int) $row->book_minor,
                    'outstanding' => (int) $row->outstanding_minor, 'straddling' => (int) $row->straddling_minor, 'lines' => (int) $row->bank_line_count, 'last_entry' => (int) $row->last_entry_id, 'last_match' => (int) $row->last_match_id];
            }
        }

        return $b;
    }

    /** @return array<int, array{account: int, date: string, amount: int, entry: int, void: string|null, payments: list<int>}> every deposit, returns not among them */
    private function depositRows(): array
    {
        $voids = DB::table('voids')->where('document_type', 'deposit')->pluck('void_date', 'document_id')->all();
        $payments = DB::table('deposit_lines')->whereNotNull('customer_payment_id')->orderBy('id')->get(['deposit_id', 'customer_payment_id'])->groupBy('deposit_id');
        $deposits = [];

        foreach (DB::table('deposits')->where('kind', 'deposit')->orderBy('id')->get() as $row) {
            $deposits[(int) $row->id] = ['account' => (int) $row->account_id, 'date' => Dates::plain((string) $row->deposit_date), 'amount' => (int) $row->amount_minor, 'entry' => (int) $row->entry_id,
                'void' => isset($voids[$row->id]) ? Dates::plain((string) $voids[$row->id]) : null,
                'payments' => isset($payments[$row->id]) ? $payments[$row->id]->map(static fn (object $line): int => (int) $line->customer_payment_id)->all() : []];
        }

        return $deposits;
    }

    /** @return array<int, array{account: int, date: string, amount: int, payment: int}> every return of a payment that had waited */
    private function returnRows(): array
    {
        $returns = [];

        foreach (DB::table('deposits')->where('kind', 'return')->orderBy('id')->get() as $row) {
            $returns[(int) $row->id] = ['account' => (int) $row->account_id, 'date' => Dates::plain((string) $row->deposit_date), 'amount' => (int) $row->amount_minor, 'payment' => (int) $row->returned_payment_id];
        }

        return $returns;
    }

    // ---- What the rows say ------------------------------------------------------------------------------------

    /** @return 'open'|'item'|'settled'|'none' where a money line stands against its account's bank start (R12); none without one */
    private function lineAtStart(array $b, int $line): string
    {
        $of = $b['money'][$line];
        $start = $b['starts'][$of['account']] ?? null;

        return match (true) {
            $start === null => 'none',
            $this->itemOf($start, $line) !== null => 'item',
            $of['date'] <= $start['date'] && $of['entry'] <= $start['last_entry'] => 'settled',
            default => 'open',
        };
    }

    private function itemOf(array $start, int $line): ?int
    {
        return array_key_first(array_filter($start['items'], static fn (array $item): bool => $item['line'] === $line));
    }

    /** @return array<string, mixed>|null the first standing statement of an account that ends on or after a day */
    private function statementTo(array $b, int $account, string $day): ?array
    {
        return array_values(array_filter($b['statements'][$account] ?? [], static fn (array $statement): bool => $statement['end'] >= $day))[0] ?? null;
    }

    /** @return array<string, mixed>|null the finished statement a match is on (T17), or that a match of lines in the books alone is locked with (R13a) */
    private function statementOver(array $b, int $match): ?array
    {
        $of = $b['matches'][$match];

        if ($of['bank'] !== []) {
            return $this->statementTo($b, $of['account'], min(array_map(static fn (int $line): string => $b['lines'][$line]['date'], $of['bank'])));
        }

        $last = max($this->datesInTheBooks($b, $of));

        return array_values(array_filter($b['statements'][$of['account']] ?? [], static fn (array $statement): bool => $statement['end'] >= $last && $statement['last_match'] >= $match))[0] ?? null;
    }

    /** @return list<string> */
    private function datesInTheBooks(array $b, array $match): array
    {
        return [...array_map(static fn (int $line): string => $b['money'][$line]['date'], $match['ledger']), ...array_map(static fn (int $item): string => $b['items'][$item]['date'], $match['item'])];
    }

    /** @return list<string> why the bank keeps an entry from being reversed: matched, on a finished statement, or settled at a bank start (R16, R19) */
    private function bankHolds(array $b, int $entry): array
    {
        $reasons = [];

        foreach (array_filter($b['money'], static fn (array $line): bool => $line['entry'] === $entry) as $id => $line) {
            $matches = [$b['held']['ledger'][$id] ?? null];

            foreach ($b['items'] as $item => $of) {
                $matches[] = $of['line'] === $id ? $b['held']['item'][$item] ?? null : null;
            }

            foreach (array_filter($matches) as $match) {
                $reasons[] = $this->statementOver($b, $match) === null ? Reasons::ENTRY_MATCHED : Reasons::ENTRY_RECONCILED;
            }

            if ($this->lineAtStart($b, $id) === 'settled') {
                $reasons[] = Reasons::ENTRY_SETTLED;
            }
        }

        return array_values(array_unique($reasons));
    }

    /** What the bank had on a day: the start's balance and every line since that counts. */
    private function bankBalanceOn(array $b, int $account, string $day): int
    {
        return $b['starts'][$account]['bank'] + array_sum(array_map(static fn (array $line): int => $line['account'] === $account && $line['counts'] && $line['date'] <= $day ? $line['amount'] : 0, $b['lines']));
    }

    // ---- The invariants -----------------------------------------------------------------------------------------

    private function assertStandingMatchesAgree(array $b, string $context): void
    {
        $this->assertSame([], $b['twice'], "invariant matches-agree: no line is in two standing matches {$context}");

        foreach ($b['matches'] as $id => $match) {
            $rows = ['bank' => $b['lines'], 'ledger' => $b['money'], 'item' => $b['items']];
            $sides = ['bank' => 0, 'ledger' => 0, 'item' => 0];

            foreach ($match['kept'] as [$side, $line, $amount]) {
                $this->assertSame($rows[$side][$line]['amount'], $amount, "invariant matches-agree: match {$id} keeps the amount of {$side} {$line} {$context}");
                $account = $side === 'item' ? null : $rows[$side][$line]['account'];
                $this->assertTrue($account === null || $account === $match['account'], "invariant matches-agree: {$side} {$line} is on match {$id}'s account {$context}");
                $sides[$side] += $amount;

                if (! $match['off']) {
                    $this->assertTrue($side !== 'bank' || $b['lines'][$line]['counts'], "invariant matches-agree: bank line {$line} of match {$id} counts {$context}");
                    $this->assertTrue($side !== 'item' || isset($b['starts'][$match['account']]['items'][$line]), "invariant matches-agree: item {$line} of match {$id} is the standing start's {$context}");
                    $this->assertTrue($side !== 'ledger' || $this->lineAtStart($b, $line) === 'open', "invariant matches-agree: money line {$line} of match {$id} is open {$context}");
                }
            }

            $this->assertSame($sides['bank'], $sides['ledger'] + $sides['item'], "invariant matches-agree: match {$id} agrees to the cent {$context}");
            $this->assertNotSame([], $match['kept'], "invariant matches-agree: match {$id} has lines {$context}");
        }
    }

    private function assertImportsHaveTheirLines(array $b, string $context): void
    {
        $lines = array_count_values(array_column($b['lines'], 'import'));

        foreach ($b['imports'] as $id => $import) {
            $this->assertSame([$import['counts'][0], $import['lines']], [$lines[$id] ?? 0, array_sum($import['counts'])], "invariant import-counts: import {$id} has the lines it says {$context}");
        }
    }

    private function assertStatementsProveThemselves(array $b, string $context): void
    {
        $standing = [];

        foreach ($b['statements'] as $account => $statements) {
            $start = $b['starts'][$account] ?? null;
            $this->assertNotNull($start, "invariant statements-hold: account {$account} has a bank start under its statements {$context}");

            foreach ($statements as $statement) {
                ['id' => $id, 'end' => $end] = $statement;
                $standing[] = $id;
                $lines = array_filter($b['lines'], static fn (array $line): bool => $line['account'] === $account && $line['counts'] && $line['date'] <= $end);
                $this->assertSame([], array_diff_key($lines, $b['held']['bank']), "invariant statements-hold: every bank line on statement {$id} is matched {$context}");

                // R1, a line at a time: what is explained by its end, and what of that lies on the other side of it.
                $explained = ['ledger' => [], 'item' => []];
                $straddling = 0;

                foreach ($b['matches'] as $n => $match) {
                    $banks = array_intersect($match['bank'], array_keys($lines));

                    if ($match['off'] || $match['account'] !== $account || ($match['bank'] !== [] ? $banks === [] : $n > $statement['last_match'] || max($this->datesInTheBooks($b, $match)) > $end)) {
                        continue;
                    }

                    $explained['ledger'] += array_flip($match['ledger']);
                    $explained['item'] += array_flip($match['item']);
                    $straddling += array_sum(array_map(static fn (int $line): int => $b['lines'][$line]['amount'], $banks))
                        - array_sum(array_map(static fn (int $line): int => $b['money'][$line]['date'] <= $end ? $b['money'][$line]['amount'] : 0, $match['ledger']))
                        - array_sum(array_map(static fn (int $item): int => $b['items'][$item]['date'] <= $end ? $b['items'][$item]['amount'] : 0, $match['item']));
                }

                $posted = array_filter($b['money'], static fn (array $line): bool => $line['account'] === $account && $line['date'] <= $end && $line['entry'] <= $statement['last_entry']);
                $open = array_filter($posted, fn (array $line, int $n): bool => ! isset($explained['ledger'][$n]) && $this->lineAtStart($b, $n) === 'open', ARRAY_FILTER_USE_BOTH);
                $books = array_sum(array_column($posted, 'amount'));
                $outstanding = array_sum(array_column($open, 'amount')) + array_sum(array_column(array_diff_key($start['items'], $explained['item']), 'amount'));

                $this->assertSame(
                    [$this->bankBalanceOn($b, $account, $end), $books, $outstanding, $straddling, count($lines), $books - $outstanding + $straddling],
                    [$statement['closing'], $statement['books'], $statement['outstanding'], $statement['straddling'], $statement['lines'], $statement['closing']],
                    "invariant statements-hold: statement {$id} to {$end} proves itself from the rows {$context}",
                );
                $this->assertSame($this->bankReports[$id] ?? null, app(StatementReading::class)->report(Reconciliation::query()->findOrFail($id))?->csv(), "invariant statements-hold: statement {$id} reads as it did when it was finished {$context}");
            }
        }

        sort($standing);
        $this->assertSame(array_keys($this->bankReports), $standing, "invariant statements-hold: the statements that stand are those finished and not undone {$context}");
    }

    private function assertUndepositedFundsAreTheirPayments(string $context): void
    {
        $seen = json_encode([DB::table('customer_payments')->max('id'), DB::table('deposits')->max('id'), DB::table('voids')->max('id')]);

        if ($seen === $this->bankFundsSeen) {
            return;
        }

        $this->bankFundsSeen = $seen;
        $account = $this->genAccounts['undeposited_funds'];
        $deposits = $this->depositRows();
        $voids = DB::table('voids')->where('document_type', 'customer_payment')->pluck('void_date', 'document_id')->map(static fn (mixed $date): string => Dates::plain((string) $date))->all();
        $payments = [];

        foreach (DB::table('customer_payments')->where('account_id', $account)->orderBy('id')->get(['id', 'payment_date', 'amount_minor']) as $row) {
            $payments[(int) $row->id] = ['date' => Dates::plain((string) $row->payment_date), 'amount' => (int) $row->amount_minor, 'void' => $voids[$row->id] ?? null, 'in' => array_filter($deposits, static fn (array $deposit): bool => in_array((int) $row->id, $deposit['payments'], true))];
        }

        $returns = array_count_values(array_column($this->returnRows(), 'payment'));

        foreach ($payments as $id => $payment) {
            $standing = count(array_filter($payment['in'], static fn (array $deposit): bool => $deposit['void'] === null));
            $this->assertLessThan(2, $standing, "invariant undeposited-funds: payment {$id} is in one standing deposit at most {$context}");
            $this->assertSame($standing === 1 && $payment['void'] !== null ? 1 : 0, $returns[$id] ?? 0, "invariant undeposited-funds: a void payment in a standing deposit, and no other, has exactly one return (payment {$id}) {$context}");
        }

        $this->assertSame([], array_diff_key($returns, $payments), "invariant undeposited-funds: only what waited has a return's row {$context}");
        $balance = 0;

        foreach (DB::table('ledger_lines')->where('account_id', $account)->groupBy('entry_date')->orderBy('entry_date')->selectRaw('entry_date, SUM(amount_minor) AS moved')->get() as $row) {
            $day = Dates::plain((string) $row->entry_date);
            $balance += (int) $row->moved;
            $waited = array_sum(array_map(static fn (array $payment): int => $payment['date'] <= $day && ($payment['void'] === null || $payment['void'] > $day)
                && array_filter($payment['in'], static fn (array $deposit): bool => $deposit['date'] <= $day && ($deposit['void'] === null || $deposit['void'] > $day)) === [] ? $payment['amount'] : 0, $payments));
            $on = app(UndepositedFunds::class)->on($day);
            $this->assertSame([$waited, $waited, $waited, []], [$balance, $on['balance']->minor(), $on['waiting']->minor(), $on['other']], "invariant undeposited-funds: on {$day} they are the payments that waited {$context}");
        }
    }

    private function assertNothingKeptWasChanged(string $context): void
    {
        foreach (self::KEPT_FOR_GOOD as $table) {
            $rows = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): string => json_encode((array) $row, JSON_THROW_ON_ERROR))->all();
            $before = $this->bankKept[$table] ?? [];
            $this->assertSame($before, array_slice($rows, 0, count($before)), "invariant kept-for-good: no row of {$table} is edited or deleted {$context}");
            $this->bankKept[$table] = $rows;
        }
    }
}
