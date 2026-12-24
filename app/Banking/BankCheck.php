<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Expenses\ExpenseAccounts;
use App\Ledger\Dates;
use App\Ledger\LedgerFault;
use App\Models\BankMatch;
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
 * And for every match that stands (one taken off holds nothing):
 *
 *  - its two sides add up to the same, to the cent, bank lines alone to $0.00
 *    (bank_match_unequal);
 *  - with no bank line it is two or more lines in the books that a person
 *    matched, add up to $0.00 and have a reason (bank_match_one_sided);
 *  - each of its rows is one line, with that line's own amount, on the match's
 *    account; a bank line that counts, a money line that the bank start did
 *    not settle and that is not one of its items by its own name, or an item
 *    of the start that stands (bank_match_line);
 *  - no line is in two of them, on either side, nor under two names
 *    (bank_match_twice);
 *  - it says how it was made, and names a document only when it was made with
 *    one (bank_match_made).
 *
 * And of a match taken off: one made with a document says why (bank_match_made).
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

    public const MATCH_UNEQUAL = 'bank_match_unequal';

    public const MATCH_ONE_SIDED = 'bank_match_one_sided';

    public const MATCH_LINE = 'bank_match_line';

    public const MATCH_TWICE = 'bank_match_twice';

    public const MATCH_MADE = 'bank_match_made';

    /** @return list<LedgerFault> none when every standing start, every import and every standing match holds, or there is none */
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

        return [...$faults, ...$this->imports(), ...$this->lines(), ...$this->matches(), ...$this->madeWithADocument()];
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

    /** How many matches stand, for the command's last line. */
    public function matchCount(): int
    {
        return $this->standingMatches()->count();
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

    /** @return list<LedgerFault> */
    private function matches(): array
    {
        $starts = $this->standing()->orderBy('bank_starts.id')->get(['bank_starts.*'])->keyBy('account_id');
        $ticked = DB::table('bank_start_items')->whereNotNull('ledger_line_id')->get(['bank_start_id', 'ledger_line_id'])
            ->mapWithKeys(static fn (object $item): array => ["{$item->bank_start_id}|{$item->ledger_line_id}" => true])->all();
        $faults = [];
        $sides = [];
        $held = [];

        foreach ($this->standingMatches()->orderBy('bank_matches.id')->get(['bank_matches.id', 'bank_matches.made', 'bank_matches.reason']) as $row) {
            $sides[(int) $row->id] = ['bank' => Money::zero(), 'books' => Money::zero(), 'bank lines' => 0, 'lines' => 0, 'made' => $row->made, 'reason' => trim((string) $row->reason)];
        }

        $rows = $this->standingMatches()
            ->join('bank_match_lines', 'bank_match_lines.bank_match_id', '=', 'bank_matches.id')
            ->leftJoin('bank_lines', 'bank_lines.id', '=', 'bank_match_lines.bank_line_id')
            ->leftJoin('bank_import_removals', 'bank_import_removals.bank_import_id', '=', 'bank_lines.bank_import_id')
            ->leftJoin('ledger_lines', 'ledger_lines.id', '=', 'bank_match_lines.ledger_line_id')
            ->leftJoin('bank_start_items', 'bank_start_items.id', '=', 'bank_match_lines.start_item_id')
            ->leftJoin('bank_starts', 'bank_starts.id', '=', 'bank_start_items.bank_start_id')
            ->select([
                'bank_match_lines.*', 'bank_matches.account_id',
                'bank_lines.account_id as bank_account', 'bank_lines.line_date', 'bank_lines.amount_minor as bank_minor', 'bank_import_removals.id as import_removal',
                'ledger_lines.account_id as money_account', 'ledger_lines.entry_id', 'ledger_lines.entry_date', 'ledger_lines.amount_minor as money_minor',
                'bank_starts.account_id as item_account', 'bank_start_items.bank_start_id', 'bank_start_items.ledger_line_id as item_line', 'bank_start_items.amount_minor as item_minor',
            ])
            ->lazyById(1000, 'bank_match_lines.id', 'id');

        foreach ($rows as $row) {
            $match = (int) $row->bank_match_id;
            $start = $starts->get($row->account_id);
            $side = $row->bank_line_id !== null ? 'bank' : 'books';
            $sides[$match][$side] = $sides[$match][$side]->plus(Money::ofMinor((string) $row->amount_minor));
            $sides[$match]['bank lines'] += $row->bank_line_id !== null ? 1 : 0;
            $sides[$match]['lines']++;
            $why = self::wrongInAMatch($row, $start, isset($ticked["{$start?->id}|{$row->ledger_line_id}"]));

            if ($why !== null) {
                $faults[] = new LedgerFault(self::MATCH_LINE, "Bank match {$match}: {$why}.");
            }

            // An item stands for its money line, so the two are one line under two names.
            $names = array_filter([
                $row->bank_line_id === null ? null : "bank line {$row->bank_line_id}",
                $row->ledger_line_id === null ? null : "money line {$row->ledger_line_id}",
                $row->start_item_id === null ? null : ($row->item_line === null ? "bank start item {$row->start_item_id}" : "money line {$row->item_line}"),
            ]);

            foreach ($names as $name) {
                if (isset($held[$name])) {
                    $faults[] = new LedgerFault(self::MATCH_TWICE, $held[$name] === $match
                        ? "Bank match {$match} holds {$name} twice."
                        : "Bank matches {$held[$name]} and {$match} both hold {$name}. A line is in one match at most.");
                }

                $held[$name] ??= $match;
            }
        }

        foreach ($sides as $match => $side) {
            if ($side['bank lines'] === 0) {
                $why = match (true) {
                    $side['lines'] < 2 => 'fewer than two lines in the books',
                    ! $side['books']->isZero() => 'lines in the books that add up to '.$side['books']->formatSigned().', not $0.00',
                    $side['made'] !== 'matched' => 'it was not made by matching lines in the books to each other',
                    $side['reason'] === '' => 'no reason for matching lines in the books to each other',
                    default => null,
                };

                if ($why !== null) {
                    $faults[] = new LedgerFault(self::MATCH_ONE_SIDED, "Bank match {$match} has no bank line, and {$why}.");
                }
            } elseif (! $side['bank']->equals($side['books'])) {
                $faults[] = new LedgerFault(self::MATCH_UNEQUAL, sprintf('Bank match %d: the bank\'s lines add up to %s and the books\' to %s.', $match, $side['bank']->formatSigned(), $side['books']->formatSigned()));
            }
        }

        return $faults;
    }

    /** What is wrong with one row of a standing match, or null. */
    private static function wrongInAMatch(object $row, ?object $start, bool $ticked): ?string
    {
        $named = count(array_filter([$row->bank_line_id, $row->ledger_line_id, $row->start_item_id], static fn (mixed $id): bool => $id !== null));
        [$name, $account, $amount] = match (true) {
            $row->bank_line_id !== null => ["bank line {$row->bank_line_id}", $row->bank_account, $row->bank_minor],
            $row->ledger_line_id !== null => ["money line {$row->ledger_line_id}", $row->money_account, $row->money_minor],
            default => ["bank start item {$row->start_item_id}", $row->item_account, $row->item_minor],
        };

        return match (true) {
            $named !== 1 => "its row {$row->id} names ".($named === 0 ? 'no line' : 'more than one line'),
            $account === null => "{$name} is not there",
            (string) $account !== (string) $row->account_id => "{$name} is on another account",
            (string) $amount !== (string) $row->amount_minor => sprintf('it says %s for %s, which is %s', Money::ofMinor((string) $row->amount_minor)->formatSigned(), $name, Money::ofMinor((string) $amount)->formatSigned()),
            $start === null => "it stands on an account with no bank start, so {$name} has nothing to be matched under",
            $row->bank_line_id !== null => match (true) {
                $row->import_removal !== null => "{$name} was taken off with its import",
                Dates::plain((string) $row->line_date) <= Dates::plain((string) $start->start_date) => "{$name} is dated on or before the bank start, so it does not count",
                default => null,
            },
            $row->ledger_line_id !== null => match (true) {
                $ticked => "{$name} is an item of the bank start, and is matched as that item only",
                Dates::plain((string) $row->entry_date) <= Dates::plain((string) $start->start_date) && (int) $row->entry_id <= (int) $start->last_entry_id => "{$name} was settled at the bank start",
                default => null,
            },
            (string) $row->bank_start_id !== (string) $start->id => "{$name} is from a bank start that does not stand",
            default => null,
        };
    }

    /** @return list<LedgerFault> */
    private function madeWithADocument(): array
    {
        $faults = [];
        $rows = DB::table('bank_matches')->leftJoin('bank_match_removals', 'bank_match_removals.bank_match_id', '=', 'bank_matches.id')
            ->select(['bank_matches.*', 'bank_match_removals.id as removal', 'bank_match_removals.reason as removal_reason'])
            ->lazyById(1000, 'bank_matches.id', 'id');

        foreach ($rows as $match) {
            $document = $match->document_type !== null && $match->document_id !== null;
            $why = match (true) {
                ! in_array($match->made, BankMatch::MADE, true) => 'does not say how it was made',
                $match->made === 'matched' && ($match->document_type !== null || $match->document_id !== null) => 'only matched what was recorded already, but names a document it was made with',
                $match->made !== 'matched' && ! $document => 'was made with a document, but does not name it',
                $match->made !== 'matched' && $match->removal !== null && trim((string) $match->removal_reason) === '' => 'was made with a document and taken off with no reason',
                default => null,
            };

            if ($why !== null) {
                $faults[] = new LedgerFault(self::MATCH_MADE, "Bank match {$match->id} {$why}.");
            }
        }

        return $faults;
    }

    private function standingMatches(): Builder
    {
        return DB::table('bank_matches')->whereNotExists(static function ($query): void {
            $query->from('bank_match_removals')->whereColumn('bank_match_removals.bank_match_id', 'bank_matches.id');
        });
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
