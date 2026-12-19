<?php

namespace Tests\Support;

use Anvil\Core\Money;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\Fingerprint;
use App\Ledger\FiscalYear;
use App\Ledger\LedgerCheck;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\IncomeStatement;
use App\Ledger\Reports\TrialBalance;
use App\Ledger\Sequences;
use Illuminate\Support\Facades\DB;

/**
 * The framework plan's "Done when" invariants as assertions any test can run
 * on any ledger state, each named so a failure says which invariant broke.
 * They read the stored rows with DB::table(), never through the services they
 * check, so a service that lies about what it wrote is still caught.
 *
 *  - assertEveryEntryBalances: at least two lines, none of zero, adding up to zero;
 *  - assertTheLedgerSumsToZero: the whole ledger, read exactly (brick/math);
 *  - assertNumbersAreGaplessAndUnique: per sequence, 1 to next-1, each once;
 *  - assertTheFingerprintChainVerifies: recomputed from the stored rows;
 *  - assertLinesCarryTheirEntrysDate, assertEachEntryIsReversedAtMostOnce;
 *  - assertTheReportsAgree: trial balance debits equal credits, the balance
 *    sheet balances, net income agrees between the income statement and the
 *    balance sheet, retained earnings is what is posted plus every earlier
 *    year's net income, and receivables and payables by contact equal their
 *    accounts, on a date;
 *  - assertTheLedgerCheckPasses: LedgerCheck finds nothing;
 *  - ledgerSnapshot / assertNothingWritten / assertOnlyAdded: what a
 *    refusal (nothing at all) and a posting (only additions) may do.
 */
trait ChecksLedgerInvariants
{
    /** Every invariant that needs no date, then the reports on each date given. */
    protected function assertTheLedgerInvariantsHold(array $dates = [], string $context = ''): void
    {
        $this->assertEveryEntryBalances($context);
        $this->assertTheLedgerSumsToZero($context);
        $this->assertLinesCarryTheirEntrysDate($context);
        $this->assertNumbersAreGaplessAndUnique($context);
        $this->assertTheFingerprintChainVerifies($context);
        $this->assertEachEntryIsReversedAtMostOnce($context);
        $this->assertTheLedgerCheckPasses($context);

        foreach (array_unique($dates) as $date) {
            $this->assertTheReportsAgree($date, $context);
        }
    }

    protected function assertEveryEntryBalances(string $context = ''): void
    {
        $lines = [];

        foreach (DB::table('ledger_lines')->orderBy('id')->get(['entry_id', 'line_no', 'amount_minor']) as $line) {
            $lines[(int) $line->entry_id][] = $line;
        }

        foreach (DB::table('ledger_entries')->orderBy('id')->get(['id', 'number']) as $entry) {
            $own = $lines[(int) $entry->id] ?? [];
            $this->assertGreaterThanOrEqual(2, count($own), "invariant every-entry-balances: {$entry->number} has at least two lines {$context}");
            $sum = Money::zero();

            foreach ($own as $line) {
                $amount = Money::ofMinor((string) $line->amount_minor);
                $this->assertFalse($amount->isZero(), "invariant every-entry-balances: {$entry->number} line {$line->line_no} is not \$0.00 {$context}");
                $sum = $sum->plus($amount);
            }

            $this->assertTrue($sum->isZero(), "invariant every-entry-balances: {$entry->number} adds up to zero, not {$sum->formatSigned()} {$context}");
        }

        $orphans = DB::table('ledger_lines')->whereNotIn('entry_id', DB::table('ledger_entries')->select('id'))->count();
        $this->assertSame(0, $orphans, "invariant every-entry-balances: no line without its entry {$context}");
    }

    protected function assertTheLedgerSumsToZero(string $context = ''): void
    {
        $sum = Money::ofMinor((string) (DB::table('ledger_lines')->sum('amount_minor') ?? 0));
        $this->assertTrue($sum->isZero(), "invariant ledger-sums-to-zero: the whole ledger is out by {$sum->formatSigned()} {$context}");

        $debits = Money::ofMinor((string) (DB::table('ledger_lines')->where('amount_minor', '>', 0)->sum('amount_minor') ?? 0));
        $credits = Money::ofMinor((string) (DB::table('ledger_lines')->where('amount_minor', '<', 0)->sum('amount_minor') ?? 0))->negated();
        $this->assertTrue($debits->equals($credits), "invariant ledger-sums-to-zero: debits {$debits->format()} equal credits {$credits->format()} {$context}");
    }

    protected function assertLinesCarryTheirEntrysDate(string $context = ''): void
    {
        $dates = DB::table('ledger_entries')->pluck('entry_date', 'id')->map(static fn (mixed $date): string => Dates::plain((string) $date))->all();

        foreach (DB::table('ledger_lines')->get(['entry_id', 'line_no', 'entry_date']) as $line) {
            $this->assertSame($dates[(int) $line->entry_id] ?? null, Dates::plain((string) $line->entry_date), "invariant line-date: entry {$line->entry_id} line {$line->line_no} carries its entry's date {$context}");
        }
    }

    /** Each sequence that numbers entries gives 1, 2, 3 ... up to its next number less one, each to one entry, none twice. */
    protected function assertNumbersAreGaplessAndUnique(string $context = ''): void
    {
        $numbers = DB::table('ledger_entries')->orderBy('id')->pluck('number')->map(static fn (mixed $number): string => (string) $number)->all();
        $this->assertSame(count($numbers), count(array_unique($numbers)), "invariant numbers-unique: no number is used twice {$context}");

        $claimed = [];

        foreach (DB::table('sequences')->whereIn('key', app(Sequences::class)->forEntries())->get() as $sequence) {
            $prefix = $sequence->prefix.((bool) $sequence->yearly && (int) $sequence->year > 0 ? $sequence->year.'-' : '');
            $found = [];

            foreach ($numbers as $number) {
                if (preg_match('/^'.preg_quote((string) $prefix, '/').'(\d+)$/', $number, $match) === 1) {
                    $found[] = (int) $match[1];
                    $claimed[$number] = true;
                }
            }

            sort($found);
            $expected = (int) $sequence->next_number > 1 ? range(1, (int) $sequence->next_number - 1) : [];
            $this->assertSame($expected, $found, "invariant numbers-gapless: the {$sequence->key} sequence ({$sequence->year}) gave 1 to ".((int) $sequence->next_number - 1).", each to one entry {$context}");
        }

        foreach ($numbers as $number) {
            $this->assertArrayHasKey($number, $claimed, "invariant numbers-gapless: {$number} belongs to a sequence that numbers entries {$context}");
        }
    }

    protected function assertTheFingerprintChainVerifies(string $context = ''): void
    {
        $lines = [];

        foreach (DB::table('ledger_lines')->orderBy('entry_id')->orderBy('line_no')->get() as $line) {
            $lines[(int) $line->entry_id][] = (array) $line;
        }

        $previous = Fingerprint::GENESIS;

        foreach (DB::table('ledger_entries')->orderBy('id')->get() as $entry) {
            $row = (array) $entry;
            $this->assertSame(Fingerprint::of($row, $lines[(int) $entry->id] ?? [], $previous), (string) $entry->fingerprint, "invariant fingerprint-chain: {$entry->number} matches its fingerprint, chained to the entry before {$context}");
            $previous = (string) $entry->fingerprint;
        }
    }

    protected function assertEachEntryIsReversedAtMostOnce(string $context = ''): void
    {
        $reversed = DB::table('ledger_entries')->whereNotNull('reverses_entry_id')->pluck('reverses_entry_id')->map(static fn (mixed $id): int => (int) $id)->all();
        $this->assertSame(count($reversed), count(array_unique($reversed)), "invariant reversed-once: no entry has two reversals {$context}");

        $sources = DB::table('ledger_entries')->get(['source_type', 'source_id', 'source_event'])->map(static fn (object $row): string => "{$row->source_type}:{$row->source_id}:{$row->source_event}")->all();
        $this->assertSame(count($sources), count(array_unique($sources)), "invariant idempotent-by-source: each source event posted once {$context}");
    }

    protected function assertTheLedgerCheckPasses(string $context = ''): void
    {
        $faults = array_map(static fn ($fault): string => "{$fault->code}: {$fault->sentence}", app(LedgerCheck::class)->run());
        $this->assertSame([], $faults, "invariant ledger-check: anvil:ledger:check finds nothing {$context}");
    }

    /**
     * The reports agree with each other and with the lines on a date.
     */
    protected function assertTheReportsAgree(string $date, string $context = ''): void
    {
        $context = "on {$date} {$context}";
        $fiscalYear = app(FiscalYear::class);
        $yearStart = $fiscalYear->start($fiscalYear->of($date));

        $trial = app(TrialBalance::class)->on($date);
        $this->assertTrue($trial->debitTotal->equals($trial->creditTotal), "invariant reports-agree: trial balance debits {$trial->debitTotal->format()} equal credits {$trial->creditTotal->format()} {$context}");
        $totals = app(Balances::class)->trialBalanceTotals($date);
        $this->assertTrue($totals['debits']->equals($trial->debitTotal) && $totals['credits']->equals($trial->creditTotal), "invariant reports-agree: the year close's trial balance totals equal the report's {$context}");

        $sheet = app(BalanceSheet::class)->on($date);
        $this->assertTrue($sheet->balances(), "invariant reports-agree: assets {$sheet->totalAssets->format()} equal liabilities and equity {$sheet->totalLiabilitiesAndEquity()->format()} {$context}");

        $income = app(IncomeStatement::class)->between($yearStart, $date);
        $this->assertTrue($income->netIncome->equals($sheet->netIncomeThisYear), "invariant reports-agree: net income {$income->netIncome->format()} on the income statement equals the balance sheet's {$sheet->netIncomeThisYear->format()} {$context}");

        // Net income and retained earnings worked out again, from the lines alone.
        $profit = static fn (?string $from, string $to): Money => Money::ofMinor((string) (DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->whereIn('ledger_accounts.type', ['income', 'expense'])
            ->when($from !== null, static fn ($query) => $query->where('ledger_lines.entry_date', '>=', $from))
            ->where('ledger_lines.entry_date', '<=', $to)
            ->sum('ledger_lines.amount_minor') ?? 0))->negated();
        $this->assertTrue($profit($yearStart, $date)->equals($income->netIncome), "invariant reports-agree: the income statement's net income is the year's income less expenses {$context}");

        $retainedId = DB::table('ledger_accounts')->where('role', 'retained_earnings')->value('id');
        $posted = $retainedId === null ? Money::zero() : Money::ofMinor((string) (DB::table('ledger_lines')->where('account_id', $retainedId)->where('entry_date', '<=', $date)->sum('amount_minor') ?? 0))->negated();
        $earlier = $profit(null, Dates::addDays($yearStart, -1));
        $this->assertTrue($posted->plus($earlier)->equals($sheet->retainedEarnings), "invariant reports-agree: retained earnings {$sheet->retainedEarnings->format()} is what is posted to it plus every earlier year's net income {$context}");

        // Receivables and payables by contact equal their accounts, on the trial balance and in the lines.
        $byContact = app(ByContact::class)->on($date);
        $signed = [];

        foreach ($trial->rows as $row) {
            if ($row['account'] !== null) {
                $signed[$row['account']->id] = $row['debit']->minus($row['credit']);
            }
        }

        foreach (['receivables' => $byContact->receivables, 'payables' => $byContact->payables] as $role => $side) {
            $accountId = DB::table('ledger_accounts')->where('role', $role)->value('id');

            if ($accountId === null) {
                continue;
            }

            $balance = $signed[(int) $accountId] ?? Money::zero();
            $expected = $role === 'receivables' ? $balance : $balance->negated();
            $this->assertTrue($side['total']->equals($expected), "invariant reports-agree: {$role} by contact {$side['total']->format()} equal the {$role} account {$expected->format()} {$context}");

            $rows = Money::sum(array_map(static fn (array $row): Money => $row['amount'], $side['rows']));
            $this->assertTrue($rows->equals($side['total']), "invariant reports-agree: the {$role} rows add up to their total {$context}");
            $this->assertNotContains(null, array_column($side['rows'], 'contact_id'), "invariant contact-on-receivables-and-payables: no {$role} line without a contact {$context}");
        }
    }

    /**
     * Every row of the tables a ledger change may touch, as stored.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    protected function ledgerSnapshot(): array
    {
        $snapshot = [];

        foreach (['ledger_entries', 'ledger_lines', 'sequences', 'lock_changes', 'activity_history', 'journal_drafts', 'journal_draft_lines', 'ledger_accounts', 'contacts'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $snapshot;
    }

    /** A refusal writes nothing at all: no entry, line, number, lock change, history line, draft, account or contact. */
    protected function assertNothingWritten(array $before, string $context = ''): void
    {
        foreach ($this->ledgerSnapshot() as $table => $rows) {
            $this->assertSame($before[$table], $rows, "invariant refusal-writes-nothing: {$table} is unchanged {$context}");
        }
    }

    /**
     * The ledger's insert-only tables only gained rows: every row there before
     * is there still, exactly as it was.
     */
    protected function assertOnlyAdded(array $before, string $context = ''): void
    {
        $now = $this->ledgerSnapshot();

        foreach (['ledger_entries', 'ledger_lines', 'lock_changes', 'activity_history'] as $table) {
            $this->assertSame($before[$table], array_slice($now[$table], 0, count($before[$table])), "invariant posted-never-changes: every row of {$table} is as it was {$context}");
        }
    }
}
