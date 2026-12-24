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
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankMatch;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\BankStartRemoval;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\Reconciliation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Bank starts (the bank import plan's section H): from which day Books keeps
 * a bank or card account's bank lines, and what the bank's balance was on it.
 * A start posts nothing. It is taken only when the books' balance on the day,
 * less what the bank had not shown yet, is the bank's balance to the cent.
 *
 * What the bank had not shown is ticked among the account's money lines up to
 * the day, or typed as an old item: a check or deposit from before the books
 * began, which is inside the opening balance and has no line of its own.
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The ledger's writer lock, first and only: a start names no contact and
 *     no document, so there is nothing to lock before it. Then the request
 *     key, read plainly: a start already given with it is returned.
 *  2. Every refusal at once, nothing written. The sums are checked last, and
 *     only when everything they are made of can be read.
 *  3. The start, its items and the history line.
 *
 * Every other row is read plainly under that lock, the largest ids too, so a
 * writer holding the ledger never waits for one of these tables' rows (0.8's
 * lesson; ExpenseWriter::nextId() says why).
 */
final class BankStarts
{
    /** The most outstanding items of one start, ticked and typed together. */
    public const ITEMS_LIMIT = 1000;

    public const NUMBER_LIMIT = 100;

    public const REASON_LIMIT = 200;

    /** The largest balance or old item, either way: the largest amount any form takes. */
    public const AMOUNT_LIMIT = SettlementForms::AMOUNT_LIMIT;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly Lock $lock,
        private readonly BankStartReading $reading,
    ) {}

    /**
     * Give an account's bank start, or return the one this form already gave.
     * $fields: ['account_id' => int, 'start_date' => 'YYYY-MM-DD',
     * 'bank_minor' => int (the bank's balance with the ledger's sign:
     * BankBalance::stored()), 'outstanding' => the ids of the ledger lines
     * ticked, 'old_items' => [['date' => 'YYYY-MM-DD', 'number' => ?string,
     * 'amount_minor' => int, below zero for a check], ...]].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function give(array $fields, string $requestKey): BankStart
    {
        RequestKeys::require($requestKey);

        try {
            return DB::transaction(function () use ($fields, $requestKey): BankStart {
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $read = $this->read($fields);

                if ($read['refusals'] !== []) {
                    throw new Refused($read['refusals']);
                }

                return $this->write($read, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * What give() would do with this form now, writing nothing and locking
     * nothing: every refusal, and the sums as far as they can be worked out
     * (null without an account and a date).
     *
     * @param  array<string, mixed>  $fields  as give() takes them
     * @return array{refusals: list<Refusal>, sums: StartSums|null}
     */
    public function preview(array $fields): array
    {
        $read = $this->read($fields);

        return ['refusals' => $read['refusals'], 'sums' => $read['sums']];
    }

    /**
     * Take a start off, while no match and no finished statement of the
     * account stands on it. A start already off stays as it was taken off, and
     * that removal is returned, so sending the form twice needs no key (R11).
     *
     * @throws Refused nothing was written
     */
    public function takeOff(BankStart|int $start, ?string $reason = null): BankStartRemoval
    {
        $id = $start instanceof BankStart ? $start->id : $start;
        $reason = SettlementForms::text($reason);

        try {
            return DB::transaction(function () use ($id, $reason): BankStartRemoval {
                $this->numbering->holdLedger();
                $start = BankStart::query()->findOrFail($id);
                $existing = $this->removalOf($id);

                if ($existing !== null) {
                    return $existing;
                }

                $refusals = $this->whyItStays($start);

                if ($reason !== null && mb_strlen($reason) > self::REASON_LIMIT) {
                    $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.');
                }

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                $removal = BankStartRemoval::query()->create([
                    'bank_start_id' => $id, 'reason' => $reason, 'removed_at' => Clock::utc(), 'removed_by' => auth()->id(),
                ]);

                History::record(Action::BANK_START_TAKEN_OFF, Action::SUBJECT_BANK_START, $id, null, [
                    'account_id' => $start->account_id, 'start_date' => Dates::plain($start->start_date), 'reason' => $reason,
                ]);

                return $removal;
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->removalOf($id) ?? throw $collision;
        }
    }

    /** @return list<Refusal> why the start cannot be taken off now, none when it can: what takeOff() asks, and its page before the question */
    public function whyItStays(BankStart $start): array
    {
        $refusals = [];

        if (BankMatch::query()->where('account_id', $start->account_id)->whereDoesntHave('removal')->exists()) {
            $refusals[] = Refusal::of(Reasons::BANK_START_HAS_MATCH);
        }

        if (Reconciliation::query()->where('account_id', $start->account_id)->whereDoesntHave('undo')->exists()) {
            $refusals[] = Refusal::of(Reasons::BANK_START_RECONCILED);
        }

        return $refusals;
    }

    /** The start a form already gave, if any, taken off since or not (a plain read, under the ledger's lock). */
    public function byRequestKey(string $requestKey): ?BankStart
    {
        return BankStart::query()->where('request_key', $requestKey)->first();
    }

    private function removalOf(int $startId): ?BankStartRemoval
    {
        return BankStartRemoval::query()->where('bank_start_id', $startId)->first();
    }

    /**
     * The form read against the books as they are: its values, its items as
     * their rows will be, the sums, and every refusal.
     *
     * @param  array<string, mixed>  $fields
     * @return array{account: LedgerAccount|null, date: string|null, last_entry_id: int, items: list<array{ledger_line_id: int|null, old_date: string|null, old_number: string|null, amount_minor: int}>, sums: StartSums|null, refusals: list<Refusal>}
     */
    private function read(array $fields): array
    {
        $accountId = SettlementForms::integer($fields['account_id'] ?? null);
        $account = $accountId === null ? null : LedgerAccount::query()->find($accountId);
        $given = SettlementForms::text($fields['start_date'] ?? null);
        $date = $given !== null && Dates::isDate($given) ? $given : null;
        $bank = SettlementForms::integer($fields['bank_minor'] ?? null);
        $booksStart = $this->lock->booksStart();
        $lastEntryId = (int) LedgerEntry::query()->max('id');

        $refusals = [...$this->account($account), ...self::date($date, $booksStart), ...self::balance($bank)];
        [$items, $itemRefusals] = $this->items($fields, $account, $date, $booksStart, $lastEntryId);
        array_push($refusals, ...$itemRefusals);

        $sums = $account === null || $date === null ? null : new StartSums(
            Money::ofMinor((string) BankStartReading::linesWhenGiven($account->id, $date, $lastEntryId)->sum('amount_minor'))->minor(),
            Money::sum(array_map(static fn (array $item): Money => Money::ofMinor($item['amount_minor']), $items))->minor(),
            $bank,
        );

        // Said only when all it is made of could be read: a difference that a misread item makes would mislead.
        if ($refusals === [] && $account !== null && $sums !== null && ! $sums->agree()) {
            $refusals[] = Refusal::of(Reasons::START_DOES_NOT_AGREE, self::disagreement($account, $sums));
        }

        return ['account' => $account, 'date' => $date, 'last_entry_id' => $lastEntryId, 'items' => $items, 'sums' => $sums, 'refusals' => $refusals];
    }

    /** @return list<Refusal> a bank or card account, not retired, with no start standing */
    private function account(?LedgerAccount $account): array
    {
        if ($account === null || ! ExpenseAccounts::isMoney($account)) {
            return [Refusal::of(Reasons::ACCOUNT_NOT_MONEY, 'Choose a bank or card account that is in the chart and not retired.')];
        }

        $standing = $this->reading->standing($account->id);

        return $standing === null ? [] : [Refusal::of(Reasons::BANK_START_STANDS, sprintf(
            '%s %s has a bank start already, dated %s. Take it off first, then give another.',
            $account->code,
            $account->name,
            Dates::words(Dates::plain($standing->start_date)),
        ))];
    }

    /** @return list<Refusal> a date, not after today and not before the books start */
    private static function date(?string $date, ?string $booksStart): array
    {
        if ($date === null) {
            return [Refusal::of(Reasons::DATE_INVALID)];
        }

        $refusals = [];

        if ($date > Clock::date()) {
            $refusals[] = Refusal::of(Reasons::START_DATE_IN_FUTURE);
        }

        if ($booksStart !== null && $date < $booksStart) {
            $refusals[] = Refusal::of(Reasons::BEFORE_BOOKS_START, sprintf('The books start on %s. A bank start is on or after that.', Dates::words($booksStart)));
        }

        return $refusals;
    }

    /** @return list<Refusal> the bank's balance: readable, $0.00 and below zero too, and not too large */
    private static function balance(?int $bank): array
    {
        return match (true) {
            $bank === null => [Refusal::of(Reasons::AMOUNT_INVALID, 'Give the bank\'s balance on the start date, as an amount.')],
            abs($bank) > self::AMOUNT_LIMIT => [Refusal::of(Reasons::AMOUNT_TOO_LARGE, 'The bank\'s balance is at most $999,999,999,999.99.')],
            default => [],
        };
    }

    /**
     * The outstanding items: the lines ticked, in id order (ticked twice is
     * ticked), then the old items as typed, a row left empty left out.
     *
     * @param  array<string, mixed>  $fields
     * @return array{0: list<array{ledger_line_id: int|null, old_date: string|null, old_number: string|null, amount_minor: int}>, 1: list<Refusal>}
     */
    private function items(array $fields, ?LedgerAccount $account, ?string $date, ?string $booksStart, int $lastEntryId): array
    {
        $ticked = is_array($fields['outstanding'] ?? null) ? array_values($fields['outstanding']) : [];
        $typed = is_array($fields['old_items'] ?? null) ? array_values($fields['old_items']) : [];

        if (count($ticked) + count($typed) > self::ITEMS_LIMIT) {
            return [[], [Refusal::of(Reasons::TOO_MANY_START_ITEMS)]];
        }

        $items = [];
        $refusals = [];

        // Whether a line belongs to the start can be told only of an account and a date.
        if ($ticked !== [] && $account !== null && $date !== null) {
            $ids = array_values(array_unique(array_map(static fn (mixed $id): int => SettlementForms::integer($id) ?? 0, $ticked)));
            $lines = BankStartReading::linesWhenGiven($account->id, $date, $lastEntryId)->whereIn('id', $ids)->orderBy('id')->get();

            if ($lines->count() !== count($ids)) {
                $refusals[] = Refusal::of(Reasons::NOT_A_MONEY_LINE, sprintf('Something ticked as outstanding is not on %s %s up to %s. Look at the list again.', $account->code, $account->name, Dates::words($date)));
            }

            foreach ($lines as $line) {
                /** @var LedgerLine $line */
                $items[] = ['ledger_line_id' => $line->id, 'old_date' => null, 'old_number' => null, 'amount_minor' => $line->amount_minor];
            }
        }

        // Inside the opening balance, so dated by the day the books start; with no opening entry, by the bank start itself.
        $latest = $booksStart ?? $date;

        foreach ($typed as $index => $row) {
            $row = is_array($row) ? $row : [];
            $given = SettlementForms::text($row['date'] ?? null);
            $number = SettlementForms::text($row['number'] ?? null);
            $amount = $row['amount_minor'] ?? null;
            $line = $index + 1;

            if ($given === null && $number === null && ($amount === null || $amount === '')) {
                continue;
            }

            $amount = SettlementForms::integer($amount);
            $wrong = [];

            if ($given === null || ! Dates::isDate($given)) {
                $wrong[] = Refusal::of(Reasons::OLD_ITEM_DATE, 'Give the date the old item was written.', $line);
            } elseif ($latest !== null && $given > $latest) {
                $wrong[] = Refusal::of(Reasons::OLD_ITEM_DATE, $booksStart === null
                    ? sprintf('An old item is dated on or before the start date, %s.', Dates::words($latest))
                    : sprintf('The books start on %s, so an old item is dated on or before that. Anything later is in the books: tick it.', Dates::words($latest)), $line);
            }

            if ($number !== null && mb_strlen($number) > self::NUMBER_LIMIT) {
                $wrong[] = Refusal::of(Reasons::TOO_LONG, 'An old item\'s number is at most '.self::NUMBER_LIMIT.' characters.', $line);
            }

            if ($amount === null) {
                $wrong[] = Refusal::of(Reasons::AMOUNT_INVALID, 'Give the old item\'s amount, below zero for a check.', $line);
            } elseif ($amount === 0) {
                $wrong[] = Refusal::of(Reasons::ZERO_AMOUNT, 'An old item is $0.00. Give its amount, or leave the row out.', $line);
            } elseif (abs($amount) > self::AMOUNT_LIMIT) {
                $wrong[] = Refusal::of(Reasons::AMOUNT_TOO_LARGE, 'An old item is at most $999,999,999,999.99.', $line);
            }

            if ($wrong === []) {
                $items[] = ['ledger_line_id' => null, 'old_date' => $given, 'old_number' => $number, 'amount_minor' => (int) $amount];
            }

            array_push($refusals, ...$wrong);
        }

        return [$items, $refusals];
    }

    /**
     * "The bank's balance is $0.01 less than it comes to: 4,897.65 in the books
     * and 850.00 outstanding make 5,747.65." A card's is said as what is owed,
     * so more is more owed.
     */
    private static function disagreement(LedgerAccount $account, StartSums $sums): string
    {
        $card = $account->subtype === 'credit_card';
        $side = static fn (int $minor): Money => Money::ofMinor($card ? -$minor : $minor);
        $plain = static fn (Money $amount): string => ($amount->isNegative() ? Money::MINUS : '').$amount->plain();

        $difference = $side((int) $sums->difference());
        $outstanding = $side($sums->outstanding);
        $books = $plain($side($sums->books)).($card ? ' owed in the books' : ' in the books');
        $comesTo = $plain($side($sums->comesTo()));

        return sprintf(
            '%s is %s %s than it comes to: %s. Look for a balance read a day early or late, or a check or deposit not ticked.',
            $card ? 'What the card is owed' : 'The bank\'s balance',
            $difference->formatUnsigned(),
            $difference->isNegative() ? 'less' : 'more',
            match (true) {
                $outstanding->isZero() => "{$books} and nothing outstanding",
                $outstanding->isNegative() => "{$books} and {$outstanding->plain()} outstanding make {$comesTo}",
                default => "{$books} less {$outstanding->plain()} outstanding make {$comesTo}",
            },
        );
    }

    /** @param  array{account: LedgerAccount|null, date: string|null, last_entry_id: int, items: list<array{ledger_line_id: int|null, old_date: string|null, old_number: string|null, amount_minor: int}>, sums: StartSums|null, refusals: list<Refusal>}  $read  with no refusals */
    private function write(array $read, string $requestKey): BankStart
    {
        ['account' => $account, 'date' => $date, 'sums' => $sums, 'items' => $items] = $read;

        if ($account === null || $date === null || $sums?->bank === null) {
            throw new LogicException('A bank start without its account, date or balance is refused before it is written.');
        }

        $values = [
            'account_id' => $account->id, 'start_date' => $date, 'bank_minor' => $sums->bank,
            'book_minor' => $sums->books, 'last_entry_id' => $read['last_entry_id'],
        ];

        $start = BankStart::query()->create($values + [
            'id' => (int) BankStart::query()->max('id') + 1,
            'request_key' => $requestKey, 'started_at' => Clock::utc(), 'started_by' => auth()->id(),
        ]);

        $itemId = (int) BankStartItem::query()->max('id');

        foreach ($items as $item) {
            BankStartItem::query()->create(['id' => ++$itemId, 'bank_start_id' => $start->id] + $item);
        }

        History::record(Action::BANK_START_GIVEN, Action::SUBJECT_BANK_START, $start->id, null, $values + [
            'outstanding_minor' => $sums->outstanding, 'items' => count($items),
        ]);

        return $start;
    }
}
