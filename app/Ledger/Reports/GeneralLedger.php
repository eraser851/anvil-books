<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * The general ledger (the framework plan's section H): for an account, or
 * every account, from one date to another, the balance before, every line
 * (date, number, the entry's memo, the line's own memo, contact, Debit,
 * Credit and the balance after it) and the balance after. Lines in date
 * order, then posting order, then line order.
 *
 * Balances are signed as the lines are (plus a debit). An income or expense
 * account counts from the start of the fiscal year (the fixture's
 * convention), so its balance before is the year's to the day before, and
 * when the range runs into a new fiscal year its running balance starts
 * again at zero there (that line is marked "year_start"); its balance after
 * is then the trial balance's figure. The retained earnings account shows
 * only what is posted to it: the worked-out figure is the trial balance's.
 *
 * For every account, the ledger holds each account with a line in the range
 * or a balance before it; asked for one account, it holds that account
 * whatever it has.
 */
final class GeneralLedger
{
    public function __construct(private readonly Earnings $earnings) {}

    /** @throws \InvalidArgumentException a date that is not one, or a range that ends before it starts */
    public function between(string $from, string $to, LedgerAccount|int|null $account = null): GeneralLedgerReport
    {
        Dates::require($from);
        Dates::require($to);

        if ($to < $from) {
            throw new \InvalidArgumentException("The range ends ({$to}) before it starts ({$from}).");
        }

        $accounts = Earnings::accounts();
        $only = $account === null ? null : ($account instanceof LedgerAccount ? $account->id : $account);
        $ledgers = [];

        foreach ($accounts as $id => $candidate) {
            if ($only !== null && $id !== $only) {
                continue;
            }

            $ledger = $this->ledger($candidate, $from, $to);

            if ($only !== null || $ledger['lines'] !== [] || ! $ledger['balance_before']->isZero()) {
                $ledgers[] = $ledger;
            }
        }

        return new GeneralLedgerReport($from, $to, $ledgers);
    }

    /**
     * @return array{account: LedgerAccount, balance_before: Money, lines: list<array{date: string, entry_id: int, number: string, memo: string, line_memo: string|null, contact_id: int|null, contact: string|null, debit: Money, credit: Money, balance: Money, year_start: bool}>, balance_after: Money}
     */
    private function ledger(LedgerAccount $account, string $from, string $to): array
    {
        $restarts = Earnings::restartsEachYear($account);
        $before = DB::table('ledger_lines')->where('account_id', $account->id)->where('entry_date', '<', $from);

        if ($restarts) {
            $before->where('entry_date', '>=', $this->earnings->yearStart($from));
        }

        $running = Money::ofMinor((string) ($before->sum('amount_minor') ?? 0));
        $balanceBefore = $running;
        $year = $this->earnings->yearStart($from);

        $rows = DB::table('ledger_lines')
            ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'ledger_lines.contact_id')
            ->where('ledger_lines.account_id', $account->id)
            ->where('ledger_lines.entry_date', '>=', $from)
            ->where('ledger_lines.entry_date', '<=', $to)
            ->orderBy('ledger_lines.entry_date')
            ->orderBy('ledger_lines.entry_id')
            ->orderBy('ledger_lines.line_no')
            ->get([
                'ledger_lines.entry_date', 'ledger_lines.entry_id', 'ledger_lines.amount_minor', 'ledger_lines.memo as line_memo', 'ledger_lines.contact_id',
                'ledger_entries.number', 'ledger_entries.memo', 'contacts.name as contact',
            ]);

        $lines = [];

        foreach ($rows as $row) {
            $date = Dates::plain((string) $row->entry_date);
            $yearStart = false;

            if ($restarts && $this->earnings->yearStart($date) !== $year) {
                $year = $this->earnings->yearStart($date);
                $running = Money::zero();
                $yearStart = true;
            }

            $amount = Money::ofMinor((string) $row->amount_minor);
            $running = $running->plus($amount);

            $lines[] = [
                'date' => $date,
                'entry_id' => (int) $row->entry_id,
                'number' => (string) $row->number,
                'memo' => (string) $row->memo,
                'line_memo' => $row->line_memo === null ? null : (string) $row->line_memo,
                'contact_id' => $row->contact_id === null ? null : (int) $row->contact_id,
                'contact' => $row->contact === null ? null : (string) $row->contact,
                'debit' => $amount->isPositive() ? $amount : Money::zero(),
                'credit' => $amount->isNegative() ? $amount->negated() : Money::zero(),
                'balance' => $running,
                'year_start' => $yearStart,
            ];
        }

        // An income or expense account whose range ends in a later fiscal year than its last line starts that year at zero.
        if ($restarts && $this->earnings->yearStart($to) !== $year) {
            $running = Money::zero();
        }

        return ['account' => $account, 'balance_before' => $balanceBefore, 'lines' => $lines, 'balance_after' => $running];
    }
}
