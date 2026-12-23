<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\LedgerFault;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The bank's side of `anvil:ledger:check` (the bank import plan's section H),
 * reading the rows themselves, never through the models, as LedgerCheck does.
 * For every bank start that stands:
 *
 *  - an account has one (bank_start_twice);
 *  - each item is a money line or an old item, never both and never neither;
 *    a money line is one of the start's account, in the books when the start
 *    was given, up to its date, with its own amount (bank_start_item);
 *  - the books' balance it keeps is what the account's lines add up to, and
 *    that less its items is the bank's balance (bank_start_unequal).
 *
 * A start taken off counts for nothing and is not checked. It only reads.
 */
final class BankCheck
{
    public const START_TWICE = 'bank_start_twice';

    public const START_ITEM = 'bank_start_item';

    public const START_UNEQUAL = 'bank_start_unequal';

    /** @return list<LedgerFault> none when every standing start holds, or there is none */
    public function run(): array
    {
        $faults = [];
        $seen = [];

        foreach ($this->standing()->orderBy('bank_starts.id')->get(['bank_starts.*', 'ledger_accounts.code', 'ledger_accounts.name']) as $start) {
            $name = sprintf('The bank start of %s %s on %s', $start->code, $start->name, Dates::plain((string) $start->start_date));

            if (isset($seen[(int) $start->account_id])) {
                $faults[] = new LedgerFault(self::START_TWICE, "{$name} stands beside another of the same account. An account has one.");
            }

            $seen[(int) $start->account_id] = true;
            [$outstanding, $items] = $this->items($start, $name);
            array_push($faults, ...$items, ...$this->sums($start, $name, $outstanding));
        }

        return $faults;
    }

    /** How many bank starts stand, for the command's last line. */
    public function count(): int
    {
        return $this->standing()->count();
    }

    private function standing(): Builder
    {
        return DB::table('bank_starts')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'bank_starts.account_id')
            ->whereNotExists(static function ($query): void {
                $query->from('bank_start_removals')->whereColumn('bank_start_removals.bank_start_id', 'bank_starts.id');
            });
    }

    /** @return array{0: Money, 1: list<LedgerFault>} what the items add up to, and what is wrong with them */
    private function items(object $start, string $name): array
    {
        $faults = [];
        $outstanding = Money::zero();

        $rows = DB::table('bank_start_items')
            ->leftJoin('ledger_lines', 'ledger_lines.id', '=', 'bank_start_items.ledger_line_id')
            ->where('bank_start_items.bank_start_id', $start->id)
            ->orderBy('bank_start_items.id')
            ->get(['bank_start_items.*', 'ledger_lines.id as line_id', 'ledger_lines.account_id', 'ledger_lines.entry_id', 'ledger_lines.entry_date', 'ledger_lines.amount_minor as line_minor']);

        foreach ($rows as $item) {
            $amount = Money::ofMinor((string) $item->amount_minor);
            $outstanding = $outstanding->plus($amount);
            $isLine = $item->ledger_line_id !== null;
            $isOld = $item->old_date !== null || $item->old_number !== null;

            $why = match (true) {
                $isLine && $isOld => 'is a money line and an old item at once',
                ! $isLine && $item->old_date === null => 'is neither a money line nor an old item with its date',
                ! $isLine => null,
                $item->line_id === null => 'names a money line that is not in the ledger',
                (string) $item->account_id !== (string) $start->account_id => 'names a money line of another account',
                (int) $item->entry_id > (int) $start->last_entry_id => 'names a money line posted after the start was given',
                Dates::plain((string) $item->entry_date) > Dates::plain((string) $start->start_date) => 'names a money line dated after it',
                ! $amount->equals(Money::ofMinor((string) $item->line_minor)) => sprintf('says %s, but its money line is %s', $amount->formatSigned(), Money::ofMinor((string) $item->line_minor)->formatSigned()),
                default => null,
            };

            if ($why === null && $amount->isZero()) {
                $why = 'is $0.00';
            }

            if ($why !== null) {
                $faults[] = new LedgerFault(self::START_ITEM, "{$name}: item {$item->id} {$why}.");
            }
        }

        return [$outstanding, $faults];
    }

    /** @return list<LedgerFault> */
    private function sums(object $start, string $name, Money $outstanding): array
    {
        $faults = [];
        $stored = Money::ofMinor((string) $start->book_minor);
        $bank = Money::ofMinor((string) $start->bank_minor);

        $books = Money::ofMinor((string) DB::table('ledger_lines')
            ->where('account_id', $start->account_id)
            ->where('entry_date', '<=', Dates::plain((string) $start->start_date))
            ->where('entry_id', '<=', $start->last_entry_id)
            ->sum('amount_minor'));

        if (! $stored->equals($books)) {
            $faults[] = new LedgerFault(self::START_UNEQUAL, sprintf('%s keeps %s as the books\' balance, but the account\'s lines add up to %s.', $name, $stored->format(), $books->format()));
        }

        if (! $stored->minus($outstanding)->equals($bank)) {
            $faults[] = new LedgerFault(self::START_UNEQUAL, sprintf('%s: %s in the books less %s outstanding is %s, not the bank\'s balance of %s.', $name, $stored->format(), $outstanding->format(), $stored->minus($outstanding)->format(), $bank->format()));
        }

        return $faults;
    }
}
