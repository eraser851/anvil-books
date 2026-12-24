<?php

namespace App\Banking;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Expenses\ExpenseAccounts;
use App\History\Action;
use App\History\History;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankMatchRemoval;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Matching (the bank import plan's section E): a person's word that these bank
 * lines are those money lines. Nothing here posts, and nothing matches by
 * itself: BankSuggestions only proposes.
 *
 * A match is a group. On one side are bank lines of one account; on the other,
 * money lines of the same account and items of its bank start. The two sides
 * are equal to the cent, with no tolerance. Bank lines may also stand alone
 * when they add up to $0.00 (a bank's error and its correction), and so may
 * two or more lines in the books (the books' error and its correction), with a
 * reason, which the match keeps (R13a). Neither moves a figure.
 *
 * A line is in one standing match at most. No key of the database can say so,
 * because a match taken off keeps its rows, so it is the ledger's lock that
 * makes it true: every write is one transaction (the caller's when one is
 * open) that takes the lock first and only, then reads the request key, then
 * everything else, plainly under it. BankCheck looks for a breach.
 *
 * A form carries, beside its request key, each bank line's attempt: how many
 * of the line's matches were taken off when the form was shown (R11). It is
 * counted again under the lock, and a form of an earlier attempt is refused.
 */
final class BankMatches
{
    /** The most lines of one match, both sides together. */
    public const LINES_LIMIT = 500;

    public const REASON_LIMIT = 200;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly BankStartReading $starts,
        private readonly BankLineReading $lines,
        private readonly BankMatchReading $matches,
    ) {}

    /**
     * Match lines, or return the match this form already made. $fields:
     * ['account_id' => int, 'bank_lines' => [['id' => int, 'attempt' => int],
     * ...], 'ledger_lines' => ids of money lines, 'start_items' => ids of the
     * bank start's items, 'reason' => string]. A line named twice is named
     * once. The reason is asked, and kept, only when no bank line is named.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function make(array $fields, string $requestKey): BankMatch
    {
        RequestKeys::require($requestKey);

        try {
            return DB::transaction(function () use ($fields, $requestKey): BankMatch {
                $this->numbering->holdLedger();

                return $this->byRequestKey($requestKey) ?? $this->write($this->read($fields), $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * Confirm several matches: "Confirm these 9". Each is a form of its own,
     * with its own key, checks and transaction, one after the other; one that
     * is refused leaves the rest as they are. The answers are in the order and
     * under the keys given, so the page can say how many were matched and which
     * were not. The same list sent again answers with the first matches.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{fields: array<string, mixed>, request_key: string}>  $forms
     * @return array<TKey, ConfirmedMatch>
     */
    public function confirm(array $forms): array
    {
        return array_map(function (array $form): ConfirmedMatch {
            try {
                return new ConfirmedMatch($this->make($form['fields'], $form['request_key']));
            } catch (Refused $refused) {
                return new ConfirmedMatch(null, $refused);
            }
        }, $forms);
    }

    /**
     * Take a match off. Its rows stay and hold nothing, and its lines can be
     * matched again. A reason is asked only when the match recorded the
     * document, or the return of a payment. A match already off stays as it was
     * taken off, and that removal is returned, so the form needs no key (R11).
     *
     * @throws Refused nothing was written
     */
    public function takeOff(BankMatch|int $match, ?string $reason = null): BankMatchRemoval
    {
        $id = $match instanceof BankMatch ? $match->id : $match;
        $reason = SettlementForms::text($reason);

        try {
            return DB::transaction(function () use ($id, $reason): BankMatchRemoval {
                $this->numbering->holdLedger();
                $match = BankMatch::query()->findOrFail($id);
                $existing = $this->removalOf($id);

                if ($existing !== null) {
                    return $existing;
                }

                $refusals = $this->whyItStays($match);

                if ($reason === null && $match->made !== 'matched') {
                    $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Say why the match is taken off: it was made together with what it recorded, which stays in the books.');
                } elseif ($reason !== null && mb_strlen($reason) > self::REASON_LIMIT) {
                    $refusals[] = self::reasonTooLong();
                }

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                $removal = BankMatchRemoval::query()->create([
                    'bank_match_id' => $id, 'reason' => $reason, 'removed_at' => Clock::utc(), 'removed_by' => auth()->id(),
                ]);

                History::record(Action::BANK_MATCH_TAKEN_OFF, Action::SUBJECT_BANK_MATCH, $id, null, [
                    'account_id' => $match->account_id, 'made' => $match->made, 'reason' => $reason,
                ]);

                return $removal;
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->removalOf($id) ?? throw $collision;
        }
    }

    /**
     * Match a bank line with what was just recorded from it: the one way a
     * match says it was made with a document. Only BankRecordings and
     * ReturnedPayments call it, inside their own transaction, once the service
     * that wrote the document has taken every lock; the ledger is asked for
     * again here and is held already.
     *
     * The bank line is judged as make() judges one, but each row that decides
     * is read with a shared lock: the service before may have read something
     * plainly before it waited for the ledger (the void of a payment does), and
     * on MySQL a plain read would then miss a match made meanwhile. The money
     * line was posted in this very transaction, so nobody else has it yet and
     * a plain read says all there is of it.
     *
     * @param  array{made: 'recorded'|'returned', document_type: string, document_id: int, rule_id?: int}  $made  rule_id: the bank rule that suggested it
     *
     * @throws Refused the line changed, is matched, or does not count: the caller's transaction must not commit
     */
    public function ofWhatWasMade(BankLine $line, int $attempt, LedgerLine $money, string $requestKey, array $made): BankMatch
    {
        $this->numbering->holdLedger();

        return $this->write($this->read([
            'account_id' => $line->account_id,
            'bank_lines' => [['id' => $line->id, 'attempt' => $attempt]],
            'ledger_lines' => [$money->id],
        ], true), $requestKey, $made, true);
    }

    /**
     * Why ofWhatWasMade() would refuse the bank's side now, the same rules asked before anything is recorded: writing
     * nothing and locking nothing, for a question. The money line is not there yet, and nothing can be wrong with it:
     * one just posted is in no match and is settled by no bank start.
     *
     * @return list<Refusal>
     */
    public function refusalsFrom(BankLine $line, int $attempt): array
    {
        try {
            [$account, $start] = $this->accountAndStart($line->account_id, false);
        } catch (Refused $refused) {
            return $refused->refusals();
        }

        return $this->bankSide($account, $start, [$line->id => $attempt], BankLine::query()->whereKey($line->id)->get(), false);
    }

    /** The match a form already made, if any, taken off since or not (under the ledger's lock; a plain read unless told otherwise). */
    public function byRequestKey(string $requestKey, bool $locked = false): ?BankMatch
    {
        return BankMatch::query()->where('request_key', $requestKey)->when($locked, static fn ($query) => $query->sharedLock())->first();
    }

    private function removalOf(int $matchId): ?BankMatchRemoval
    {
        return BankMatchRemoval::query()->where('bank_match_id', $matchId)->first();
    }

    /**
     * The form read against the books as they are now. Call it with the ledger held.
     *
     * @param  array<string, mixed>  $fields
     * @param  bool  $locked  whether what decides about the bank's side is read with shared locks (ofWhatWasMade() says why)
     * @return array{account: LedgerAccount, bank: Collection<int, BankLine>, money: Collection<int, LedgerLine>, items: Collection<int, BankStartItem>, reason: string|null}
     *
     * @throws Refused every reason that applies; the sums are judged last, once everything they are made of may be matched
     */
    private function read(array $fields, bool $locked = false): array
    {
        [$account, $start] = $this->accountAndStart(SettlementForms::integer($fields['account_id'] ?? null), $locked);
        $attempts = self::attemptsGiven($fields['bank_lines'] ?? null);
        $moneyIds = self::ids($fields['ledger_lines'] ?? null);
        $itemIds = self::ids($fields['start_items'] ?? null);

        $alone = $attempts === [];
        $reason = $alone && is_string($fields['reason'] ?? null) ? SettlementForms::text($fields['reason']) : null;

        if ($alone && count($moneyIds) + count($itemIds) < 2) {
            throw Refused::because(Reasons::MATCH_NEEDS_LINES);
        }

        if (count($attempts) + count($moneyIds) + count($itemIds) > self::LINES_LIMIT) {
            throw Refused::because(Reasons::TOO_MANY_MATCH_LINES);
        }

        $bank = BankLine::query()->whereIn('id', array_keys($attempts))->orderBy('id')->when($locked, static fn ($query) => $query->sharedLock())->get();
        $money = LedgerLine::query()->with('entry')->whereIn('id', $moneyIds)->orderBy('id')->get();
        $items = BankStartItem::query()->with(['start', 'ledgerLine'])->whereIn('id', $itemIds)->orderBy('id')->get();

        $refusals = [
            ...$this->bankSide($account, $start, $attempts, $bank, $locked),
            ...$this->moneySide($account, $start, $moneyIds, $money),
            ...$this->startItems($account, $start, $itemIds, $items),
        ];

        if ($refusals === []) {
            $refusals = self::sums($bank, $money, $items);
        }

        if ($alone && $reason === null) {
            $refusals[] = Refusal::of(Reasons::GROUP_WITHOUT_A_REASON);
        } elseif ($reason !== null && mb_strlen($reason) > self::REASON_LIMIT) {
            $refusals[] = self::reasonTooLong();
        }

        return $refusals === [] ? ['account' => $account, 'bank' => $bank, 'money' => $money, 'items' => $items, 'reason' => $reason] : throw new Refused($refusals);
    }

    /**
     * @return array{0: LedgerAccount, 1: BankStart}
     *
     * @throws Refused not a bank or card account, or one with no bank start, which has nothing to match
     */
    private function accountAndStart(?int $accountId, bool $locked): array
    {
        $account = $accountId === null ? null : LedgerAccount::query()->find($accountId);

        if ($account === null || ! ExpenseAccounts::isMoney($account)) {
            throw Refused::because(Reasons::ACCOUNT_NOT_MONEY, 'Choose a bank or card account that is in the chart and not retired.');
        }

        return [$account, $this->starts->standing($account->id, $locked) ?? throw Refused::because(
            Reasons::NO_BANK_START,
            "{$account->code} {$account->name} has no bank start yet, so it has nothing to match. Give one first.",
        )];
    }

    /**
     * Each bank line: of this account, one that counts (R27), as the form saw it (R11), and in no standing match.
     *
     * @param  array<int, int|null>  $attempts
     * @param  Collection<int, BankLine>  $bank
     * @return list<Refusal>
     */
    private function bankSide(LedgerAccount $account, BankStart $start, array $attempts, Collection $bank, bool $locked): array
    {
        $ids = array_keys($attempts);
        $counting = array_flip($this->lines->countingOf($start, $ids, $locked));
        $now = $this->matches->attempts($ids, $locked);
        $matched = $this->matches->standing(BankMatchReading::BANK_LINE, $ids, $locked);
        $refusals = $bank->count() === count($ids) ? [] : [Refusal::of(Reasons::BANK_LINE_NOT_COUNTED, 'One of the bank\'s lines chosen is not in the books. Look at the list again.')];

        foreach ($bank as $line) {
            $name = sprintf('The bank\'s line of %s for %s', Dates::words(Dates::plain($line->line_date)), $line->amount()->formatSigned());

            $refusals[] = match (true) {
                $line->account_id !== $account->id => Refusal::of(Reasons::ANOTHER_ACCOUNT, "{$name} is not on {$account->code} {$account->name}. Both sides of a match are on one account."),
                ! isset($counting[$line->id]) => Refusal::of(Reasons::BANK_LINE_NOT_COUNTED, "{$name} no longer counts: its import was taken off, or it is dated on or before the bank start. Look at the list again."),
                ($now[$line->id] ?? 0) !== $attempts[$line->id] => Refusal::of(Reasons::LINE_CHANGED, "{$name} has changed since you opened the form: a match of it was taken off. Look at it again, then match it."),
                isset($matched[$line->id]) => Refusal::of(Reasons::BANK_LINE_MATCHED, "{$name} is matched already. Take that match off first, or choose another line."),
                default => null,
            };
        }

        return array_values(array_filter($refusals));
    }

    /**
     * Each money line: of this account, not settled at the bank start and not one of its items (R12), and in no standing match.
     *
     * @param  list<int>  $ids
     * @param  Collection<int, LedgerLine>  $money
     * @return list<Refusal>
     */
    private function moneySide(LedgerAccount $account, BankStart $start, array $ids, Collection $money): array
    {
        if ($ids === []) {
            return [];
        }

        $settled = array_flip($this->starts->settledLines($start)->whereIn('id', $ids)->pluck('id')->all());
        $ticked = array_flip($start->items()->whereIn('ledger_line_id', $ids)->pluck('ledger_line_id')->all());
        $matched = $this->matches->standing(BankMatchReading::MONEY_LINE, $ids);
        $refusals = $money->count() === count($ids) ? [] : [Refusal::of(Reasons::NOT_A_MONEY_LINE, 'Something chosen in the books is not there. Look at the list again.')];

        foreach ($money as $line) {
            $name = "{$line->entry->number} of ".Dates::words(Dates::plain($line->entry_date));

            $refusals[] = match (true) {
                $line->account_id !== $account->id => Refusal::of(Reasons::ANOTHER_ACCOUNT, "The line of {$name} is not on {$account->code} {$account->name}. Both sides of a match are on one account."),
                isset($settled[$line->id]) => Refusal::of(Reasons::MONEY_LINE_SETTLED, sprintf('%s was already at the bank when the bank start of %s was given, so it is not matched. Choose another line.', $name, Dates::words(Dates::plain($start->start_date)))),
                isset($ticked[$line->id]) => Refusal::of(Reasons::START_ITEM_BY_ITS_LINE, "{$name} was outstanding at the bank start. Choose it from the start's outstanding items."),
                isset($matched[$line->id]) => Refusal::of(Reasons::MONEY_LINE_MATCHED, "{$name} is matched already. Take that match off first, or choose another line."),
                default => null,
            };
        }

        return array_values(array_filter($refusals));
    }

    /**
     * Each item: of the bank start that stands, and in no standing match.
     *
     * @param  list<int>  $ids
     * @param  Collection<int, BankStartItem>  $items
     * @return list<Refusal>
     */
    private function startItems(LedgerAccount $account, BankStart $start, array $ids, Collection $items): array
    {
        $matched = $this->matches->standing(BankMatchReading::START_ITEM, $ids);
        $refusals = $items->count() === count($ids) ? [] : [Refusal::of(Reasons::NOT_A_MONEY_LINE, 'Something chosen from the bank start is not there. Look at the list again.')];

        foreach ($items as $item) {
            $name = sprintf('The outstanding item of %s for %s', Dates::words(MoneyItem::ofStartItem($item)->date), $item->amount()->formatSigned());

            $refusals[] = match (true) {
                $item->start->account_id !== $account->id => Refusal::of(Reasons::ANOTHER_ACCOUNT, "{$name} is not on {$account->code} {$account->name}. Both sides of a match are on one account."),
                $item->bank_start_id !== $start->id => Refusal::of(Reasons::NOT_A_MONEY_LINE, "{$name} is from a bank start that was taken off. Look at the list again."),
                isset($matched[$item->id]) => Refusal::of(Reasons::MONEY_LINE_MATCHED, "{$name} is matched already. Take that match off first, or choose another line."),
                default => null,
            };
        }

        return array_values(array_filter($refusals));
    }

    /**
     * The two sides, to the cent.
     *
     * @param  Collection<int, BankLine>  $bank
     * @param  Collection<int, LedgerLine>  $money
     * @param  Collection<int, BankStartItem>  $items
     * @return list<Refusal>
     */
    private static function sums(Collection $bank, Collection $money, Collection $items): array
    {
        $banks = self::sum($bank);
        $books = self::sum($money)->plus(self::sum($items));

        return match (true) {
            $banks->equals($books) => [],
            $money->isEmpty() && $items->isEmpty() => [Refusal::of(Reasons::SIDES_NOT_EQUAL, sprintf(
                'Nothing in the books is chosen, and the bank\'s lines add up to %s. Choose what they are in the books. Bank lines alone are matched only when they add up to $0.00.',
                $banks->formatSigned(),
            ))],
            $bank->isEmpty() => [Refusal::of(Reasons::SIDES_NOT_EQUAL, sprintf(
                'None of the bank\'s lines is chosen, and the lines in the books add up to %s. Choose the bank\'s line for them. Lines in the books alone are matched only when they add up to $0.00.',
                $books->formatSigned(),
            ))],
            default => [Refusal::of(Reasons::SIDES_NOT_EQUAL, sprintf(
                'The bank\'s side adds up to %s and the books\' to %s, a difference of %s. Choose other lines, or record what the difference is, such as a fee.',
                $banks->formatSigned(),
                $books->formatSigned(),
                $banks->minus($books)->formatUnsigned(),
            ))],
        };
    }

    /** @param  Collection<int, covariant BankLine|LedgerLine|BankStartItem>  $lines */
    private static function sum(Collection $lines): Money
    {
        return Money::sum($lines->map(static fn (BankLine|LedgerLine|BankStartItem $line): Money => $line->amount())->all());
    }

    /** @return list<Refusal> why the match cannot be taken off, none when it can: a finished statement holds it (T17) */
    public function whyItStays(BankMatch $match): array
    {
        $through = $this->lines->reconciledWith($match);

        return $through === null ? [] : [Refusal::of(Reasons::MATCH_RECONCILED, sprintf('This match is on the statement reconciled through %s. Undo that statement first.', Dates::words($through)))];
    }

    private static function reasonTooLong(): Refusal
    {
        return Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.');
    }

    /**
     * Write a match that was read and not refused. Call it with the ledger held.
     *
     * Recording from a bank line, and the return of a payment, write theirs here
     * too, through ofWhatWasMade(), with what made the match in $made and the
     * last ids read as everything else there is, with a shared lock.
     *
     * @param  array{account: LedgerAccount, bank: Collection<int, BankLine>, money: Collection<int, LedgerLine>, items: Collection<int, BankStartItem>, reason: string|null}  $read
     * @param  array{made: string, document_type?: string, document_id?: int, rule_id?: int}  $made
     */
    private function write(array $read, string $requestKey, array $made = ['made' => 'matched'], bool $locked = false): BankMatch
    {
        ['account' => $account, 'bank' => $bank, 'money' => $money, 'items' => $items, 'reason' => $reason] = $read;

        $lock = static fn ($query) => $query->sharedLock();
        $match = BankMatch::query()->create($made + [
            'id' => (int) BankMatch::query()->when($locked, $lock)->max('id') + 1, 'account_id' => $account->id, 'reason' => $reason,
            'request_key' => $requestKey, 'matched_at' => Clock::utc(), 'matched_by' => auth()->id(),
        ]);

        $id = (int) BankMatchLine::query()->when($locked, $lock)->max('id');
        $rows = [];

        foreach ([[BankMatchReading::BANK_LINE, $bank], [BankMatchReading::MONEY_LINE, $money], [BankMatchReading::START_ITEM, $items]] as [$column, $lines]) {
            foreach ($lines as $line) {
                $rows[] = [$column => $line->id, 'id' => ++$id, 'bank_match_id' => $match->id, 'amount_minor' => $line->amount_minor]
                    + [BankMatchReading::BANK_LINE => null, BankMatchReading::MONEY_LINE => null, BankMatchReading::START_ITEM => null];
            }
        }

        // One statement; the keys are in one order, since a row's values are read by their place.
        BankMatchLine::query()->insert(array_map(static function (array $row): array {
            ksort($row);

            return $row;
        }, $rows));

        History::record(Action::BANK_MATCHED, Action::SUBJECT_BANK_MATCH, $match->id, null, [
            'account_id' => $account->id, ...$made, 'amount_minor' => self::sum($bank)->minor(), 'reason' => $reason,
            'bank_lines' => $bank->modelKeys(), 'ledger_lines' => $money->modelKeys(), 'start_items' => $items->modelKeys(),
        ]);

        return $match;
    }

    /**
     * The bank lines a form names, each with the attempt it carries: null when it carries none that can be read, or two
     * that differ, which no line's attempt is.
     *
     * @return array<int, int|null>
     */
    private static function attemptsGiven(mixed $rows): array
    {
        $attempts = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = SettlementForms::integer(is_array($row) ? $row['id'] ?? null : null) ?? 0;
            $attempt = SettlementForms::integer(is_array($row) ? $row['attempt'] ?? null : null);
            $attempts[$id] = array_key_exists($id, $attempts) && $attempts[$id] !== $attempt ? null : $attempt;
        }

        return $attempts;
    }

    /** @return list<int> each once; one that can't be read is 0, which no line has */
    private static function ids(mixed $ids): array
    {
        return array_values(array_unique(array_map(static fn (mixed $id): int => SettlementForms::integer($id) ?? 0, is_array($ids) ? array_values($ids) : [])));
    }
}
