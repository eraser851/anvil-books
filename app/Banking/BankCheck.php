<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Expenses\ExpenseAccounts;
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
 *  - its account is a bank or card account, and not retired: the chart
 *    refuses to retire or re-kind one while its start stands
 *    (bank_start_account);
 *  - each item is a money line or an old item, never both and never neither;
 *    a money line is one of the start's account, in the books when the start
 *    was given, up to its date, with its own amount (bank_start_item);
 *  - the books' balance it keeps is what the account's lines add up to, and
 *    that less its items is the bank's balance (bank_start_unequal).
 *
 * A start taken off counts for nothing and is not checked.
 *
 * And for every import, taken off or not, since a line taken off keeps its
 * place in the numbering of the lines alike:
 *
 *  - its six counts add up to the file's lines, and it has as many lines as
 *    it says came in, one at least (bank_import_counts);
 *  - each of its lines is on its account, dated inside the file's dates, not
 *    of zero, and has the identity its own words and figures give (bank_line);
 *  - no two lines of an account have the same identity and ordinal
 *    (bank_line_twice).
 *
 * It only reads.
 */
final class BankCheck
{
    public const START_TWICE = 'bank_start_twice';

    public const START_ITEM = 'bank_start_item';

    public const START_UNEQUAL = 'bank_start_unequal';

    public const START_ACCOUNT = 'bank_start_account';

    public const IMPORT_COUNTS = 'bank_import_counts';

    public const LINE = 'bank_line';

    public const LINE_TWICE = 'bank_line_twice';

    /** @return list<LedgerFault> none when every standing start and every import holds, or there is none */
    public function run(): array
    {
        $faults = [];
        $seen = [];

        foreach ($this->standing()->orderBy('bank_starts.id')->get(['bank_starts.*', 'ledger_accounts.code', 'ledger_accounts.name', 'ledger_accounts.subtype', 'ledger_accounts.retired_at']) as $start) {
            $name = sprintf('The bank start of %s %s on %s', $start->code, $start->name, Dates::plain((string) $start->start_date));

            if (isset($seen[(int) $start->account_id])) {
                $faults[] = new LedgerFault(self::START_TWICE, "{$name} stands beside another of the same account. An account has one.");
            }

            if ($start->retired_at !== null || ! in_array($start->subtype, ExpenseAccounts::MONEY_SUBTYPES, true)) {
                $faults[] = new LedgerFault(self::START_ACCOUNT, sprintf(
                    '%s stands, but the account is %s. A bank start stands on a bank or card account in use.',
                    $name,
                    $start->retired_at !== null ? 'retired' : 'no longer a bank or card account',
                ));
            }

            $seen[(int) $start->account_id] = true;
            [$outstanding, $items] = $this->items($start, $name);
            array_push($faults, ...$items, ...$this->sums($start, $name, $outstanding));
        }

        return [...$faults, ...$this->imports(), ...$this->lines()];
    }

    /** How many bank starts stand, for the command's last line. */
    public function count(): int
    {
        return $this->standing()->count();
    }

    /** How many imports there are, with those taken off, and their lines. @return array{imports: int, lines: int} */
    public function importCounts(): array
    {
        return ['imports' => DB::table('bank_imports')->count(), 'lines' => DB::table('bank_lines')->count()];
    }

    /** @return list<LedgerFault> */
    private function imports(): array
    {
        $faults = [];
        $has = DB::table('bank_lines')->groupBy('bank_import_id')->selectRaw('bank_import_id, count(*) as many')->pluck('many', 'bank_import_id');

        foreach (DB::table('bank_imports')->orderBy('id')->cursor() as $import) {
            $sum = (int) $import->new_count + (int) $import->already_here_count + (int) $import->looks_alike_count
                + (int) $import->before_start_count + (int) $import->reconciled_count + (int) $import->left_out_count;
            $lines = (int) ($has[$import->id] ?? 0);

            if ($sum !== (int) $import->file_lines) {
                $faults[] = new LedgerFault(self::IMPORT_COUNTS, "Bank import {$import->id}: its counts add up to {$sum}, but the file had {$import->file_lines} lines.");
            }

            if ($lines === 0) {
                $faults[] = new LedgerFault(self::IMPORT_COUNTS, "Bank import {$import->id} has no line. A file that brings in nothing leaves no import.");
            } elseif ($lines !== (int) $import->new_count) {
                $faults[] = new LedgerFault(self::IMPORT_COUNTS, "Bank import {$import->id} says {$import->new_count} lines came in, but has {$lines}.");
            }
        }

        return $faults;
    }

    /** @return list<LedgerFault> */
    private function lines(): array
    {
        $faults = [];
        $rows = DB::table('bank_lines')
            ->leftJoin('bank_imports', 'bank_imports.id', '=', 'bank_lines.bank_import_id')
            ->select(['bank_lines.*', 'bank_imports.account_id as import_account', 'bank_imports.first_date', 'bank_imports.last_date'])
            ->lazyById(1000, 'bank_lines.id', 'id');

        foreach ($rows as $line) {
            $date = Dates::plain((string) $line->line_date);
            $why = match (true) {
                $line->import_account === null => 'belongs to no import',
                (string) $line->import_account !== (string) $line->account_id => 'is on another account than its import',
                (int) $line->amount_minor === 0 => 'is $0.00',
                $date < Dates::plain((string) $line->first_date) || $date > Dates::plain((string) $line->last_date) => "is dated {$date}, outside its import's dates",
                (int) $line->ordinal < 1 => 'has no place among the lines alike',
                $line->identity !== IncomingLine::identityOf($line->fitid, $date, (int) $line->amount_minor, (string) $line->description, $line->check_number) => 'does not have the identity its date, amount and words give',
                default => null,
            };

            if ($why !== null) {
                $faults[] = new LedgerFault(self::LINE, "Bank line {$line->id} {$why}.");
            }
        }

        $twice = DB::table('bank_lines')->groupBy('account_id', 'identity', 'ordinal')->havingRaw('count(*) > 1')
            ->selectRaw('min(id) as first_id, max(id) as last_id')->orderBy('first_id')->get();

        foreach ($twice as $pair) {
            $faults[] = new LedgerFault(self::LINE_TWICE, "Bank lines {$pair->first_id} and {$pair->last_id} are one line of the bank, kept twice.");
        }

        return $faults;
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
