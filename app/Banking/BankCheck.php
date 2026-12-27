<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Expenses\ExpenseAccounts;
use App\Invoicing\DocumentVoids;
use App\Ledger\Dates;
use App\Ledger\LedgerFault;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\Transfer;
use App\Models\VendorCreditRefund;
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
 *    one (bank_match_made);
 *  - one made with a document is of one bank line and one money line, that of
 *    the document's own entry. A document recorded from the bank's line is not
 *    void, unless the bank returned the payment, a customer's or one of bills:
 *    its void is refused while the match stands. A returned payment's match
 *    names the payment's void or its return, dated as the bank's line is
 *    (bank_match_document).
 *
 * And of a match taken off: one made with a document says why (bank_match_made).
 *
 * And of the rules, for every match, taken off or not (bank_match_rule): one
 * that names a rule names one that is there, and was recorded from the bank's
 * line, never matched by hand and never a returned payment's; and no line is
 * recorded twice by one rule, since what was undone is not suggested again.
 *
 * And for every rule, removed or not, that it says something BankRules would
 * take, whatever became of the vendor and the account it names; and of those
 * in use, that no two have one place in the order or say the same (bank_rule).
 *
 * And for every deposit and every return, void ones too, since their rows and
 * their entries stay:
 *
 *  - it is above zero and its lines add up to it (bank_deposit_unequal);
 *  - its entry says what its rows say, line for line: the bank's account
 *    first, up by the whole (down, for a return), then one line for each of
 *    its own, on its date (bank_deposit_entry);
 *  - each payment in it is one received into undeposited funds, with its own
 *    amount, on or before the deposit's date, and not void unless the bank
 *    returned it (bank_deposit_line);
 *  - no payment is in two that stand, nor twice in one (bank_deposit_twice);
 *  - a return is of one payment in a deposit that stands, voided on the
 *    return's date and not before the deposit, and has one line; it is of a
 *    payment returned once, and a match was made with it, taken off since or
 *    not (bank_return);
 *  - its void is the reversal of its own entry, and a return, or a deposit
 *    one of whose payments was returned, has none (bank_deposit_void).
 *
 * And for every finished statement, what StatementCheck says.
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

    public const MATCH_DOCUMENT = 'bank_match_document';

    public const DEPOSIT_UNEQUAL = 'bank_deposit_unequal';

    public const DEPOSIT_ENTRY = 'bank_deposit_entry';

    public const DEPOSIT_LINE = 'bank_deposit_line';

    public const DEPOSIT_TWICE = 'bank_deposit_twice';

    public const DEPOSIT_VOID = 'bank_deposit_void';

    public const RETURN_ROW = 'bank_return';

    public const MATCH_RULE = 'bank_match_rule';

    public const RULE = 'bank_rule';

    /** What can be recorded from a bank line, by what a match names it: its table and its date's column. */
    private const RECORDED = [
        Expense::DOCUMENT_TYPE => ['expenses', 'expense_date'],
        Transfer::DOCUMENT_TYPE => ['transfers', 'transfer_date'],
        DocumentVoids::CUSTOMER_PAYMENT => ['customer_payments', 'payment_date'],
        DocumentVoids::CUSTOMER_REFUND => ['customer_refunds', 'refund_date'],
        Deposit::DOCUMENT_TYPE => ['deposits', 'deposit_date'],
        BillPayment::DOCUMENT_TYPE => ['bill_payments', 'payment_date'],
        VendorCreditRefund::DOCUMENT_TYPE => ['vendor_credit_refunds', 'refund_date'],
    ];

    /** What the bank can return, by what a void names it. */
    private const RETURNABLE = [DocumentVoids::CUSTOMER_PAYMENT, BillPayment::DOCUMENT_TYPE];

    public function __construct(private readonly StatementCheck $statements) {}

    /** @return list<LedgerFault> none when every standing start, every import, every standing match, every deposit, every rule and every statement holds, or there is none */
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

        return [...$faults, ...$this->imports(), ...$this->lines(), ...$this->matches(), ...$this->madeWithADocument(), ...$this->documents(), ...$this->deposits(), ...$this->matchesByRule(), ...$this->rules(), ...$this->statements->run()];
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

    /** How many deposits there are, and how many returns, for the command's last line. @return array{deposits: int, returns: int} */
    public function depositCounts(): array
    {
        $kinds = DB::table('deposits')->groupBy('kind')->selectRaw('kind, count(*) as many')->pluck('many', 'kind');

        return ['deposits' => (int) ($kinds[Deposit::KIND_DEPOSIT] ?? 0), 'returns' => (int) ($kinds[Deposit::KIND_RETURN] ?? 0)];
    }

    /** How many rules are in use, for the command's last line. */
    public function ruleCount(): int
    {
        return DB::table('bank_rules')->whereNull('retired_at')->count();
    }

    /** How many finished statements stand, for the command's last line. */
    public function statementCount(): int
    {
        return $this->statements->count();
    }

    /** @return list<LedgerFault> */
    private function matchesByRule(): array
    {
        $faults = [];
        $matches = DB::table('bank_matches')->whereNotNull('rule_id')->leftJoin('bank_rules', 'bank_rules.id', '=', 'bank_matches.rule_id')
            ->orderBy('bank_matches.id')->select(['bank_matches.id', 'bank_matches.made', 'bank_matches.rule_id', 'bank_rules.id as rule']);

        foreach ($matches->cursor() as $match) {
            if ($match->rule === null) {
                $faults[] = new LedgerFault(self::MATCH_RULE, "Bank match {$match->id} names bank rule {$match->rule_id}, which is not there.");
            }

            if ($match->made !== 'recorded') {
                $faults[] = new LedgerFault(self::MATCH_RULE, "Bank match {$match->id} names a bank rule, but nothing was recorded with it. A rule only suggests what to record.");
            }
        }

        $twice = DB::table('bank_match_lines')->join('bank_matches', 'bank_matches.id', '=', 'bank_match_lines.bank_match_id')
            ->whereNotNull('rule_id')->whereNotNull('bank_line_id')->groupBy('bank_line_id', 'rule_id')->havingRaw('count(distinct bank_matches.id) > 1')
            ->orderBy('bank_line_id')->orderBy('rule_id')->get(['bank_line_id', 'rule_id']);

        foreach ($twice as $pair) {
            $faults[] = new LedgerFault(self::MATCH_RULE, "Bank line {$pair->bank_line_id} was recorded by bank rule {$pair->rule_id} more than once. What was undone is not suggested again.");
        }

        return $faults;
    }

    /** @return list<LedgerFault> */
    private function rules(): array
    {
        $faults = [];
        $places = [];
        $same = [];

        foreach (DB::table('bank_rules')->orderBy('id')->cursor() as $rule) {
            $number = static fn (mixed $value): ?int => $value === null ? null : (int) $value;
            $wrong = BankRules::shape([
                'account_id' => $number($rule->account_id), 'how' => $rule->how, 'text' => trim((string) $rule->text), 'direction' => $rule->direction, 'amount_minor' => $number($rule->amount_minor),
                'kind' => $rule->kind, 'contact_id' => $number($rule->contact_id), 'to_account_id' => $number($rule->to_account_id), 'memo' => $rule->memo,
            ]);

            foreach ($wrong as $refusal) {
                $faults[] = new LedgerFault(self::RULE, "Bank rule {$rule->id} is not one that can be made. {$refusal->sentence}");
            }

            if ($rule->retired_at === null) {
                if (isset($places[(int) $rule->sort_order])) {
                    $faults[] = new LedgerFault(self::RULE, "Bank rules {$places[(int) $rule->sort_order]} and {$rule->id} have the same place in the order.");
                }

                $places[(int) $rule->sort_order] ??= (int) $rule->id;
                $says = (string) json_encode([$rule->account_id, $rule->how, IncomingLine::words((string) $rule->text), $rule->direction, $rule->amount_minor, $rule->kind, $rule->contact_id, $rule->to_account_id, $rule->memo], JSON_INVALID_UTF8_SUBSTITUTE);

                if (isset($same[$says])) {
                    $faults[] = new LedgerFault(self::RULE, "Bank rules {$same[$says]} and {$rule->id} say the same.");
                }

                $same[$says] ??= (int) $rule->id;
            }
        }

        return $faults;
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

    /**
     * The document of every match that was made with one and stands. One with no bank line is named by matches() already.
     *
     * @return list<LedgerFault>
     */
    private function documents(): array
    {
        $faults = [];

        $this->standingMatches()->whereIn('made', ['recorded', 'returned'])->whereNotNull('document_type')->whereNotNull('document_id')->chunkById(500, function ($page) use (&$faults): void {
            $lines = DB::table('bank_match_lines')->leftJoin('ledger_lines', 'ledger_lines.id', '=', 'bank_match_lines.ledger_line_id')->leftJoin('bank_lines', 'bank_lines.id', '=', 'bank_match_lines.bank_line_id')
                ->whereIn('bank_match_id', $page->pluck('id'))->orderBy('bank_match_lines.id')
                ->get(['bank_match_id', 'bank_line_id', 'ledger_line_id', 'start_item_id', 'entry_id', 'line_date'])->groupBy('bank_match_id');
            $documents = $this->documentsNamed($page);
            $voids = DB::table('voids')->whereIn('document_id', $page->pluck('document_id'))->get(['id', 'document_type', 'document_id'])
                ->mapWithKeys(static fn (object $void): array => ["{$void->document_type}|{$void->document_id}" => (int) $void->id])->all();

            foreach ($page as $match) {
                $name = "{$match->document_type}|{$match->document_id}";
                $document = $documents[$name] ?? null;
                $rows = $lines[$match->id] ?? collect();
                $bank = $rows->whereNotNull('bank_line_id')->values();
                $money = $rows->whereNotNull('ledger_line_id')->values();
                $void = $voids[$name] ?? null;
                $why = match (true) {
                    count($bank) === 0 => null,
                    $document === null => $match->made === 'returned' ? 'names no payment\'s void and no return' : 'names a document that is not there',
                    count($rows) !== 2 || count($bank) !== 1 || count($money) !== 1 => 'is not of one bank line and one line in the books',
                    (string) $money[0]->entry_id !== (string) $document->entry_id => 'names a document, but holds a line of another',
                    $match->made === 'returned' && Dates::plain((string) $bank[0]->line_date) !== Dates::plain((string) $document->date) => 'names what is not dated as the bank\'s line is',
                    $match->made === 'recorded' && $void !== null && ! $this->wasReturned($match, $void) => 'stands, but what it recorded from the bank\'s line is void, and the bank did not return it',
                    default => null,
                };

                if ($why !== null) {
                    $faults[] = new LedgerFault(self::MATCH_DOCUMENT, "Bank match {$match->id} {$why}.");
                }
            }
        });

        return $faults;
    }

    /**
     * The documents a page of matches names, each with its entry and date: of a returned payment, its void or its return.
     *
     * @param  iterable<object>  $page
     * @return array<string, object> by "type|id"
     */
    private function documentsNamed(iterable $page): array
    {
        $ids = [];

        foreach ($page as $match) {
            $ids[$match->made][$match->document_type][] = (int) $match->document_id;
        }

        $found = [];
        $keep = static function (string $type, Builder $query) use (&$found): void {
            foreach ($query->get() as $row) {
                $found["{$type}|{$row->id}"] = $row;
            }
        };

        foreach (self::RECORDED as $type => [$table, $date]) {
            $keep($type, DB::table($table)->whereIn('id', $ids['recorded'][$type] ?? [])->select(['id', 'entry_id', "{$date} as date"])
                ->when($type === Deposit::DOCUMENT_TYPE, static fn (Builder $query): Builder => $query->where('kind', Deposit::KIND_DEPOSIT)));
        }

        $keep('void', DB::table('voids')->whereIn('id', $ids['returned']['void'] ?? [])->whereIn('document_type', self::RETURNABLE)->select(['id', 'reversal_entry_id as entry_id', 'void_date as date']));
        $keep(Deposit::DOCUMENT_TYPE, DB::table('deposits')->whereIn('id', $ids['returned'][Deposit::DOCUMENT_TYPE] ?? [])->where('kind', Deposit::KIND_RETURN)->select(['id', 'entry_id', 'deposit_date as date']));

        return $found;
    }

    /** Whether the bank returned the payment a match recorded: a match was made by its void, or it has a return. */
    private function wasReturned(object $match, int $void): bool
    {
        return in_array($match->document_type, self::RETURNABLE, true) && (
            DB::table('bank_matches')->where('made', 'returned')->where('document_type', 'void')->where('document_id', $void)->exists()
            // Only a customer's payment waits in undeposited funds, so only its return can be a row of deposits.
            || ($match->document_type === DocumentVoids::CUSTOMER_PAYMENT && DB::table('deposits')->where('kind', Deposit::KIND_RETURN)->where('returned_payment_id', $match->document_id)->exists())
        );
    }

    /** @return list<LedgerFault> */
    private function deposits(): array
    {
        $faults = [];
        $voids = DB::table('voids')->whereIn('document_type', [Deposit::DOCUMENT_TYPE, DocumentVoids::CUSTOMER_PAYMENT])->orderBy('id')->get(['document_type', 'document_id', 'void_date', 'reversal_entry_id']);
        $depositVoids = $voids->where('document_type', Deposit::DOCUMENT_TYPE)->keyBy('document_id');
        $paymentVoids = $voids->where('document_type', DocumentVoids::CUSTOMER_PAYMENT)->mapWithKeys(static fn (object $void): array => [(int) $void->document_id => Dates::plain((string) $void->void_date)])->all();
        $returns = DB::table('deposits')->where('kind', Deposit::KIND_RETURN)->whereNotNull('returned_payment_id')->orderBy('id')->pluck('id', 'returned_payment_id')->all();
        $matched = DB::table('bank_matches')->where('made', 'returned')->where('document_type', Deposit::DOCUMENT_TYPE)->pluck('id', 'document_id')->all();
        $dates = DB::table('deposits')->where('kind', Deposit::KIND_DEPOSIT)->pluck('deposit_date', 'id')->all();
        $holds = [];
        $lastVoid = [];
        $returned = [];

        // In order of id, a page at a time, each page's lines and entries read with it.
        DB::table('deposits')->chunkById(500, function ($page) use (&$faults, &$holds, &$lastVoid, &$returned, $depositVoids, $paymentVoids, $returns, $matched, $dates): void {
            $lines = DB::table('deposit_lines')->leftJoin('customer_payments', 'customer_payments.id', '=', 'deposit_lines.customer_payment_id')
                ->leftJoin('ledger_accounts', 'ledger_accounts.id', '=', 'customer_payments.account_id')
                ->whereIn('deposit_lines.deposit_id', $page->pluck('id'))->orderBy('deposit_lines.line_no')->orderBy('deposit_lines.id')
                ->get(['deposit_lines.*', 'customer_payments.id as payment', 'customer_payments.account_id as payment_account', 'customer_payments.amount_minor as payment_minor', 'customer_payments.payment_date', 'ledger_accounts.subtype', 'ledger_accounts.role'])
                ->groupBy('deposit_id');
            $entries = DB::table('ledger_entries')->whereIn('id', $page->pluck('entry_id'))->get()->keyBy('id');
            $posted = DB::table('ledger_lines')->whereIn('entry_id', $page->pluck('entry_id'))->orderBy('line_no')->get(['entry_id', 'account_id', 'amount_minor'])->groupBy('entry_id');
            $reversals = DB::table('ledger_entries')->whereIn('reverses_entry_id', $page->pluck('entry_id'))->pluck('id', 'reverses_entry_id')->all();

            foreach ($page as $deposit) {
                $id = (int) $deposit->id;
                $isReturn = $deposit->kind === Deposit::KIND_RETURN;
                $name = $isReturn ? "Return {$id}" : "Deposit {$id}";
                $rows = array_values(($lines[$id] ?? collect())->all());
                $void = $depositVoids->get($id);
                $sum = Money::zero();

                foreach ($rows as $row) {
                    $sum = $sum->plus(Money::ofMinor((string) $row->amount_minor));
                }

                if (! in_array($deposit->kind, [Deposit::KIND_DEPOSIT, Deposit::KIND_RETURN], true)) {
                    $faults[] = new LedgerFault(self::DEPOSIT_ENTRY, "{$name} is of the kind \"{$deposit->kind}\", which is neither a deposit nor a return.");
                }

                if ((int) $deposit->amount_minor <= 0) {
                    $faults[] = new LedgerFault(self::DEPOSIT_UNEQUAL, "{$name} is of ".Money::ofMinor((string) $deposit->amount_minor)->format().', not above $0.00.');
                }

                if (! $sum->equals(Money::ofMinor((string) $deposit->amount_minor))) {
                    $faults[] = new LedgerFault(self::DEPOSIT_UNEQUAL, sprintf('%s is of %s, but its lines add up to %s.', $name, Money::ofMinor((string) $deposit->amount_minor)->format(), $sum->format()));
                }

                $why = self::wrongEntry($deposit, $rows, $entries->get($deposit->entry_id), array_values(($posted[$deposit->entry_id] ?? collect())->all()));

                if ($why !== null) {
                    $faults[] = new LedgerFault(self::DEPOSIT_ENTRY, "{$name}: its entry {$why}.");
                }

                $reversal = $reversals[$deposit->entry_id] ?? null;
                $why = match (true) {
                    $void === null && $reversal !== null => 'was reversed, but has no void',
                    $void === null => null,
                    $isReturn => 'was voided, and a return never is',
                    (string) $void->reversal_entry_id !== (string) $reversal => 'has a void whose entry is not the reversal of its own',
                    default => null,
                };

                if ($why !== null) {
                    $faults[] = new LedgerFault(self::DEPOSIT_VOID, "{$name} {$why}.");
                }

                if ($isReturn) {
                    $why = self::wrongReturn($deposit, $rows, $holds, $paymentVoids);

                    if ($why === null && isset($returned[(int) $deposit->returned_payment_id])) {
                        $why = "is of payment {$deposit->returned_payment_id}, which return {$returned[(int) $deposit->returned_payment_id]} is of already";
                    }

                    $returned[(int) $deposit->returned_payment_id] ??= $id;
                    $why ??= match (true) {
                        Dates::plain((string) $deposit->deposit_date) < Dates::plain((string) $dates[$holds[(int) $deposit->returned_payment_id]]) => "is of payment {$deposit->returned_payment_id}, which was deposited after the return's date",
                        ! isset($matched[$id]) => 'was never matched to the bank\'s line it was made from',
                        default => null,
                    };

                    if ($why !== null) {
                        $faults[] = new LedgerFault(self::RETURN_ROW, "{$name} {$why}.");
                    }

                    continue;
                }

                if ($deposit->returned_payment_id !== null) {
                    $faults[] = new LedgerFault(self::RETURN_ROW, "{$name} names a returned payment, and only a return does.");
                }

                foreach ($rows as $row) {
                    if ($row->customer_payment_id === null) {
                        if ((int) $row->amount_minor === 0) {
                            $faults[] = new LedgerFault(self::DEPOSIT_LINE, "{$name}: line {$row->line_no} is \$0.00.");
                        }

                        continue;
                    }

                    $payment = (int) $row->customer_payment_id;
                    $date = Dates::plain((string) $deposit->deposit_date);
                    $why = match (true) {
                        $row->payment === null => 'is not there',
                        // The role can be moved to another account later, so it is not asked for: money received into a bank or card account never waited.
                        in_array($row->subtype, ExpenseAccounts::MONEY_SUBTYPES, true) && $row->role !== 'undeposited_funds' => 'was received straight into a bank account, not into undeposited funds',
                        (string) $row->payment_account !== (string) $row->account_id => 'was received into another account than the line takes it from',
                        (string) $row->payment_minor !== (string) $row->amount_minor => sprintf('is of %s, but the line says %s', Money::ofMinor((string) $row->payment_minor)->format(), Money::ofMinor((string) $row->amount_minor)->format()),
                        $date < Dates::plain((string) $row->payment_date) => "was received after the deposit's date",
                        $date < ($lastVoid[$payment] ?? '') => 'was in another deposit until after this one\'s date',
                        $void === null && isset($paymentVoids[$payment]) && ! isset($returns[$payment]) => 'is void, and the bank did not return it',
                        default => null,
                    };

                    if ($why !== null) {
                        $faults[] = new LedgerFault(self::DEPOSIT_LINE, "{$name}: payment {$payment} {$why}.");
                    }

                    if ($void !== null) {
                        $lastVoid[$payment] = max($lastVoid[$payment] ?? '', Dates::plain((string) $void->void_date));

                        continue;
                    }

                    if (isset($holds[$payment])) {
                        $faults[] = new LedgerFault(self::DEPOSIT_TWICE, $holds[$payment] === $id
                            ? "{$name} holds payment {$payment} twice."
                            : "Deposits {$holds[$payment]} and {$id} both hold payment {$payment}. A payment is in one deposit at most.");
                    }

                    $holds[$payment] ??= $id;
                }
            }
        });

        return $faults;
    }

    /**
     * How a deposit's or a return's entry differs from its rows, or null.
     *
     * @param  list<object>  $rows  its lines, in order
     * @param  list<object>  $posted  the entry's lines, in order
     */
    private static function wrongEntry(object $deposit, array $rows, ?object $entry, array $posted): ?string
    {
        // A deposit takes the bank up and what it holds down; a return the other way.
        $sign = $deposit->kind === Deposit::KIND_RETURN ? -1 : 1;
        $wanted = [[(string) $deposit->account_id, $sign * (int) $deposit->amount_minor], ...array_map(static fn (object $row): array => [(string) $row->account_id, -$sign * (int) $row->amount_minor], $rows)];
        $has = array_map(static fn (object $line): array => [(string) $line->account_id, (int) $line->amount_minor], $posted);

        return match (true) {
            $entry === null => 'is not there',
            $entry->source_type !== Deposit::DOCUMENT_TYPE || (string) $entry->source_id !== (string) $deposit->id => 'was posted from something else',
            Dates::plain((string) $entry->entry_date) !== Dates::plain((string) $deposit->deposit_date) => 'has another date',
            ($has[0] ?? null) !== $wanted[0] => 'does not have the bank\'s account, by the whole amount, as its first line',
            $has !== $wanted => 'does not have one line for each of its own, in their order',
            default => null,
        };
    }

    /**
     * What is wrong with a return's rows, or null (R14).
     *
     * @param  list<object>  $rows  its lines
     * @param  array<int, int>  $holds  each payment in a deposit that stands, made before the return
     * @param  array<int, string>  $paymentVoids  each void payment's void date
     */
    private static function wrongReturn(object $return, array $rows, array $holds, array $paymentVoids): ?string
    {
        $payment = $return->returned_payment_id;
        $paid = $payment === null ? null : DB::table('customer_payments')->where('id', $payment)->first(['account_id', 'amount_minor']);

        return match (true) {
            $paid === null => 'does not name the payment the bank returned',
            count($rows) !== 1 || $rows[0]->customer_payment_id !== null => 'does not have one line, naming no payment on it',
            (string) $rows[0]->account_id !== (string) $paid->account_id => "puts payment {$payment} back on another account than it was received into",
            (string) $return->amount_minor !== (string) $paid->amount_minor => "is not of the whole of payment {$payment}",
            ! isset($holds[(int) $payment]) => "is of payment {$payment}, which is in no deposit that stands",
            ($paymentVoids[(int) $payment] ?? null) !== Dates::plain((string) $return->deposit_date) => "is of payment {$payment}, which was not voided on the return's date",
            default => null,
        };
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
