<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;

/**
 * The journal (the framework plan's section H): every posted entry dated in a
 * range, in date order and then posting order, with its number, kind, memo,
 * source, the entry it reverses and the one that reverses it, its total (its
 * debits, which equal its credits) and its lines. With an account, only the
 * entries that have a line on it (with all their lines).
 */
final class Journal
{
    /** @throws \InvalidArgumentException a date that is not one, or a range that ends before it starts */
    public function between(string $from, string $to, LedgerAccount|int|null $account = null): JournalReport
    {
        Dates::require($from);
        Dates::require($to);

        if ($to < $from) {
            throw new \InvalidArgumentException("The range ends ({$to}) before it starts ({$from}).");
        }

        $accountId = $account instanceof LedgerAccount ? $account->id : $account;

        $entries = LedgerEntry::query()
            ->where('entry_date', '>=', $from)
            ->where('entry_date', '<=', $to)
            ->when($accountId !== null, static fn ($query) => $query->whereExists(static function ($lines) use ($accountId): void {
                $lines->from('ledger_lines')->whereColumn('ledger_lines.entry_id', 'ledger_entries.id')->where('ledger_lines.account_id', $accountId);
            }))
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $ids = $entries->pluck('id')->all();
        $numbers = LedgerEntry::query()->pluck('number', 'id')->all();
        $reversedBy = LedgerEntry::query()->whereNotNull('reverses_entry_id')->pluck('number', 'reverses_entry_id')->all();
        $lines = $ids === [] ? collect() : DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'ledger_lines.contact_id')
            ->whereIn('ledger_lines.entry_id', $ids)
            ->orderBy('ledger_lines.entry_id')
            ->orderBy('ledger_lines.line_no')
            ->get(['ledger_lines.entry_id', 'ledger_lines.line_no', 'ledger_lines.account_id', 'ledger_accounts.code', 'ledger_accounts.name', 'ledger_lines.amount_minor', 'ledger_lines.contact_id', 'contacts.name as contact', 'ledger_lines.memo'])
            ->groupBy('entry_id');

        $rows = [];

        foreach ($entries as $entry) {
            $own = [];
            $debits = Money::zero();

            foreach ($lines[$entry->id] ?? [] as $line) {
                $amount = Money::ofMinor((string) $line->amount_minor);
                $debits = $amount->isPositive() ? $debits->plus($amount) : $debits;
                $own[] = [
                    'line_no' => (int) $line->line_no,
                    'account_id' => (int) $line->account_id,
                    'code' => (string) $line->code,
                    'account' => (string) $line->name,
                    'contact_id' => $line->contact_id === null ? null : (int) $line->contact_id,
                    'contact' => $line->contact === null ? null : (string) $line->contact,
                    'debit' => $amount->isPositive() ? $amount : Money::zero(),
                    'credit' => $amount->isNegative() ? $amount->negated() : Money::zero(),
                    'memo' => $line->memo === null ? null : (string) $line->memo,
                ];
            }

            $rows[] = [
                'entry' => $entry,
                'id' => $entry->id,
                'number' => $entry->number,
                'date' => Dates::plain((string) $entry->entry_date),
                'kind' => $entry->kind,
                'memo' => $entry->memo,
                'source' => ['type' => $entry->source_type, 'id' => $entry->source_id, 'event' => $entry->source_event],
                'reverses' => $entry->reverses_entry_id === null ? null : ($numbers[$entry->reverses_entry_id] ?? null),
                'reversed_by' => $reversedBy[$entry->id] ?? null,
                'total' => $debits,
                'lines' => $own,
            ];
        }

        return new JournalReport($from, $to, $accountId, $rows);
    }
}
