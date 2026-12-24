<?php

namespace App\Banking;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Expenses\ExpenseAccounts;
use App\Expenses\ExpenseForms;
use App\History\Action;
use App\History\History;
use App\Invoicing\DocumentVoids;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Ledger\VoidChecks;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Deposits (the bank import plan's section G): customers' payments that waited
 * in undeposited funds, paid into the bank as one amount, with any other lines
 * of the slip, such as a fee taken out of it or interest with no payment at
 * all. Voided whole, never edited; its payments then wait again.
 *
 * RECORDING ONE is one database transaction, all or nothing (the caller's when
 * one is open; a caller that opens one reads nothing before calling):
 *
 *  1. The locks: the rows of the payments it names, one at a time in id order;
 *     then the ledger's writer lock. A deposit names no contact, so it locks
 *     none. The payments come before the ledger because a deposit's line names
 *     its payment by a foreign key: writing it asks for the payment's row,
 *     which a void of the payment holds while it waits for the ledger. Taken
 *     in this order, the two take turns. Only then is the request key read,
 *     plainly (a deposit's own void may hold its row while it waits for the
 *     ledger): a deposit already recorded with it is returned.
 *  2. Every refusal at once, nothing written: the date (closed books, before
 *     the books' start); a bank or card account not retired; each payment one
 *     that is there, is not void, was received into undeposited funds, is
 *     given once, is in no other deposit that stands, and is dated on or
 *     before the deposit; no payment out of a deposit voided later than this
 *     one is dated; the other lines, which keep an expense's rules
 *     (ExpenseForms::lines(), ExpenseAccounts), with no vendor to put on
 *     payables; and a total above zero. The total is worked out: it is what
 *     the payments and the other lines come to.
 *  3. The entry: the bank account up by the total, always line 1; then
 *     undeposited funds down by each payment, one line each, in the payments'
 *     order (by id); then the other lines in the form's order, each with its
 *     memo. Nothing is added together, so each payment can be found.
 *  4. The deposit's row, its lines and one history line.
 *
 * VOIDING ONE posts the ledger's Reversal of its entry and writes one row of
 * voids. The deposit's own row is locked, then the ledger; then the first
 * void, if there is one, answers. It is refused while a "return" stands for
 * one of its payments, and a return is never voided (R15). Once the bank's
 * line is matched to it, EntriesAtTheBank refuses its void: that rule is asked
 * from VoidChecks, and again by the posting.
 *
 * A return is written by ReturnedPayments, never here. It holds the payment's
 * row before the ledger, as record() does.
 */
final class Deposits
{
    public const SOURCE_TYPE = Deposit::DOCUMENT_TYPE;

    public const EVENT = 'made';

    public const REASON_LIMIT = 500;

    /** The most payments in one deposit: each one's row is locked. */
    public const PAYMENTS_LIMIT = 500;

    /**
     * The entries this service is reversing at this moment (as ExpenseVoids' own list): the ledger lets a deposit's
     * entry be reversed only then. Nothing outside this class can add to it.
     *
     * @var array<int, true>
     */
    private static array $voiding = [];

    public function __construct(
        private readonly Numbering $numbering,
        private readonly Posting $posting,
        private readonly Reversal $reversal,
        private readonly Lock $lock,
        private readonly ExpenseForms $forms,
        private readonly VoidChecks $checks,
    ) {}

    /** Whether this service is writing the void that reverses the entry right now (see $voiding). */
    public static function isVoiding(int $entryId): bool
    {
        return isset(self::$voiding[$entryId]);
    }

    /**
     * Record a deposit, or return the one this form already recorded.
     * $fields: ['deposit_date' => ?'YYYY-MM-DD' (today when left out),
     * 'account_id' => int, 'payments' => list of customer payments' ids,
     * 'lines' => list of ['account_id' => int, 'amount_minor' => int (below
     * zero for a fee), 'memo' => ?string], 'memo' => ?string].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): Deposit
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($fields['deposit_date'] ?? null, Clock::date());
        $given = self::given($fields);

        if (count($given) > self::PAYMENTS_LIMIT) {
            throw Refused::because(Reasons::TOO_MANY_DEPOSIT_PAYMENTS);
        }

        try {
            return DB::transaction(function () use ($fields, $requestKey, $date, $given): Deposit {
                $payments = self::paymentsOf($given, true);
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                [$account, $rows, $memo] = self::values($fields);
                $refusals = $this->refusals($date, $account, $given, $payments, $rows, $memo);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var LedgerAccount $account */
                /** @var list<array{account_id: int, amount_minor: int, memo: string|null}> $rows */
                return $this->write($date, $account, $payments, $rows, $memo, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same form at the same moment: the other request's deposit is the answer. Nothing of this one was written.
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * What record() would do with this form now, writing nothing and locking nothing: every refusal, and, when there
     * is none, the lines its entry would post. record() checks again. A date that is not one is a refusal like the
     * others here (App\Expenses\Expenses::preview() is the same question of an expense).
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>, lines: list<LineInput>}
     */
    public function preview(array $fields): array
    {
        $given = self::given($fields);

        if (count($given) > self::PAYMENTS_LIMIT) {
            return ['refusals' => [Refusal::of(Reasons::TOO_MANY_DEPOSIT_PAYMENTS)], 'lines' => []];
        }

        try {
            $date = SettlementForms::date($fields['deposit_date'] ?? null, Clock::date());
            $refusals = [];
        } catch (Refused $refused) {
            $date = null;
            $refusals = $refused->refusals();
        }

        $payments = self::paymentsOf($given, false);
        [$account, $rows, $memo] = self::values($fields);
        array_push($refusals, ...$this->refusals($date, $account, $given, $payments, $rows, $memo));

        if ($refusals !== []) {
            return ['refusals' => $refusals, 'lines' => []];
        }

        /** @var LedgerAccount $account */
        /** @var list<array{account_id: int, amount_minor: int, memo: string|null}> $rows */
        return ['refusals' => [], 'lines' => self::entryLines($account->id, $payments, $rows)];
    }

    /** @param array<string, mixed> $fields @return list<int|null> the payments the form names, in its order */
    private static function given(array $fields): array
    {
        return array_map(SettlementForms::integer(...), is_array($fields['payments'] ?? null) ? array_values($fields['payments']) : []);
    }

    /**
     * The form's other fields, read.
     *
     * @param  array<string, mixed>  $fields
     * @return array{0: LedgerAccount|null, 1: list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>, 2: string|null} the account, the other lines, the memo
     */
    private static function values(array $fields): array
    {
        $accountId = SettlementForms::integer($fields['account_id'] ?? null);

        return [$accountId === null ? null : LedgerAccount::query()->find($accountId), ExpenseForms::rows($fields['lines'] ?? null), SettlementForms::text($fields['memo'] ?? null)];
    }

    /**
     * Every refusal, in the order of the class's step 2.
     *
     * @param  string|null  $date  null when what was given is not a date (preview() has said so)
     * @param  list<int|null>  $given
     * @param  array<int, CustomerPayment>  $payments
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $rows
     * @return list<Refusal>
     */
    private function refusals(?string $date, ?LedgerAccount $account, array $given, array $payments, array $rows, ?string $memo): array
    {
        return [
            ...($date === null ? [] : $this->forms->dates($date, 'a deposit')),
            ...(ExpenseAccounts::isMoney($account) ? [] : [Refusal::of(Reasons::ACCOUNT_NOT_MONEY, 'Choose the bank or card account the money went into, one that is in the chart and not retired.')]),
            ...($date === null ? [] : self::payments($given, $payments, $date)),
            ...$this->otherLines($rows),
            ...self::total($given, $payments, $rows),
            ...$this->forms->referenceAndMemo(null, $memo),
        ];
    }

    /** The deposit a form already made, if any (a plain read: see the class, step 1). A return is never a form's answer. */
    public function byRequestKey(string $requestKey): ?Deposit
    {
        $found = Deposit::query()->where('request_key', $requestKey)->first();

        if ($found !== null && $found->kind !== Deposit::KIND_DEPOSIT) {
            throw new LogicException("The request key was used by {$found->label()}, not by a deposit.");
        }

        return $found;
    }

    /**
     * Void a deposit, or return the void this request (or the same void asked
     * for again) already made. Its payments are undeposited again from the
     * void's date.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function void(Deposit|int $deposit, ?string $date, string $reason, string $requestKey): DocumentVoid
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($date, Clock::date());
        $reason = trim($reason);
        $id = $deposit instanceof Deposit ? $deposit->id : $deposit;

        try {
            return DB::transaction(function () use ($id, $date, $reason, $requestKey): DocumentVoid {
                $deposit = Deposit::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $first = self::repeatOf($id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $refusals = $this->voidRefusals($deposit, $date, $reason, true);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->writeVoid($deposit, $date, $reason, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return self::repeatOf($id, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * Why a deposit can't be voided on a date: every reason void() would give
     * for it now, writing nothing and locking nothing, for its page. With no
     * reason given (null) the reason is not asked about.
     *
     * @return list<Refusal>
     */
    public function voidRefusalsOn(Deposit $deposit, string $date, ?string $reason = null): array
    {
        Dates::require($date);
        $first = DocumentVoid::query()->where('document_type', Deposit::DOCUMENT_TYPE)->where('document_id', $deposit->id)->first();

        return $first !== null ? self::alreadyVoid($first)->refusals() : $this->voidRefusals($deposit, $date, $reason === null ? null : trim($reason), false);
    }

    /**
     * The payments a form names, in id order: read plainly for a question, or
     * each one's row locked for record(). Nothing else is read here: a plain
     * read before the ledger's lock would show that transaction, on MySQL, the
     * rows as they were before it waited.
     *
     * @param  list<int|null>  $given
     * @return array<int, CustomerPayment> by id, in id order; one that is not there is left out
     */
    private static function paymentsOf(array $given, bool $locked): array
    {
        $ids = array_unique(array_filter($given, static fn (?int $id): bool => $id !== null));
        sort($ids);
        $payments = [];

        foreach ($ids as $id) {
            $payment = CustomerPayment::query()->whereKey($id)->when($locked, static fn ($query) => $query->lockForUpdate())->first();

            if ($payment !== null) {
                $payments[$payment->id] = $payment;
            }
        }

        return $payments;
    }

    /**
     * What is wrong with the payments, each in the form's order.
     *
     * @param  list<int|null>  $given
     * @param  array<int, CustomerPayment>  $payments
     * @return list<Refusal>
     */
    private static function payments(array $given, array $payments, string $date): array
    {
        $refusals = [];
        $seen = [];

        foreach ($given as $id) {
            $payment = $id === null ? null : ($payments[$id] ?? null);

            if ($payment === null) {
                $refusals[] = Refusal::of(Reasons::DEPOSIT_PAYMENT_UNKNOWN, $id === null ? null : "There is no payment {$id}. Choose from the payments waiting in undeposited funds.");

                continue;
            }

            if (isset($seen[$payment->id])) {
                $refusals[] = Refusal::of(Reasons::DEPOSIT_PAYMENT_TWICE, "Payment {$payment->id} is given twice. A payment is in a deposit once.");

                continue;
            }

            $seen[$payment->id] = true;
            array_push($refusals, ...self::payment($payment, $date));
        }

        return $refusals;
    }

    /** @return list<Refusal> */
    private static function payment(CustomerPayment $payment, string $date): array
    {
        $refusals = [];
        $name = "Payment {$payment->id} of {$payment->amount()->format()}";
        $received = Dates::plain((string) $payment->payment_date);
        $void = DocumentVoid::query()->where('document_type', DocumentVoids::CUSTOMER_PAYMENT)->where('document_id', $payment->id)->first();

        if ($void !== null) {
            $refusals[] = Refusal::of(Reasons::DEPOSIT_PAYMENT_VOID, sprintf('%s was voided on %s, so there is nothing to deposit.', $name, Dates::words(Dates::plain((string) $void->void_date))));
        }

        $account = LedgerAccount::query()->find($payment->account_id);

        if (! SettlementForms::isUndepositedFunds($account)) {
            $refusals[] = Refusal::of(Reasons::DEPOSIT_PAYMENT_NOT_UNDEPOSITED, "{$name} was received into {$account?->code} {$account?->name}, not into undeposited funds, so it is not waiting for a deposit.");
        }

        [$standing, $lastVoid] = PaymentsInDeposits::holding($payment->id, false);

        if ($standing !== null) {
            $refusals[] = Refusal::of(Reasons::PAYMENT_IN_DEPOSIT, "{$name} is in deposit {$standing} already. A payment is in one deposit at most.");
        }

        if ($date < $received) {
            $refusals[] = Refusal::of(Reasons::DEPOSIT_BEFORE_PAYMENT, sprintf('%s was received on %s. Date the deposit on or after that.', $name, Dates::words($received)));
        }

        if ($lastVoid !== null && $date < $lastVoid) {
            $refusals[] = Refusal::of(Reasons::DEPOSIT_BEFORE_DEPOSIT_VOID, sprintf('A deposit that held %s was voided on %s. Date this one on or after that.', lcfirst($name), Dates::words($lastVoid)));
        }

        return $refusals;
    }

    /**
     * The lines that are not payments: an expense's rules, with none needed. A
     * deposit names no vendor, so none of them is on payables.
     *
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $rows
     * @return list<Refusal>
     */
    private function otherLines(array $rows): array
    {
        return array_map(
            static fn (Refusal $refusal): Refusal => $refusal->reason === Reasons::PAYABLES_NEEDS_VENDOR
                ? Refusal::of($refusal->reason, 'A line on accounts payable needs a vendor, and a deposit names none. Record money a vendor gave back as a refund.', $refusal->line)
                : $refusal,
            $rows === [] ? [] : $this->forms->lines($rows, null, true, 'deposit'),
        );
    }

    /**
     * The total: above zero and not too large. Said only when everything that
     * makes it up can be read.
     *
     * @param  list<int|null>  $given
     * @param  array<int, CustomerPayment>  $payments
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $rows
     * @return list<Refusal>
     */
    private static function total(array $given, array $payments, array $rows): array
    {
        if ($given === [] && $rows === []) {
            return [Refusal::of(Reasons::DEPOSIT_EMPTY)];
        }

        $amounts = array_column($rows, 'amount_minor');
        $readable = array_filter($amounts, static fn (?int $amount): bool => $amount !== null && abs($amount) <= ExpenseForms::AMOUNT_LIMIT);

        if (count($readable) !== count($rows) || count($rows) > ExpenseForms::LINES_LIMIT || array_diff($given, array_keys($payments)) !== []) {
            return [];
        }

        $total = self::sum($payments, $rows);

        return match (true) {
            $total <= 0 => [Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO, sprintf('The deposit comes to %s. A deposit puts more than $0.00 in the bank.', Money::ofMinor($total)->format()))],
            $total > ExpenseForms::AMOUNT_LIMIT => [Refusal::of(Reasons::AMOUNT_TOO_LARGE)],
            default => [],
        };
    }

    /**
     * @param  array<int, CustomerPayment>  $payments
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $rows
     */
    private static function sum(array $payments, array $rows): int
    {
        return array_sum(array_map(static fn (CustomerPayment $payment): int => $payment->amount_minor, $payments)) + (int) array_sum(array_column($rows, 'amount_minor'));
    }

    /**
     * The entry's lines (see the class, step 3): what write() posts, and what preview() shows.
     *
     * @param  array<int, CustomerPayment>  $payments  in id order
     * @param  list<array{account_id: int, amount_minor: int, memo: string|null}>  $rows
     * @return list<LineInput>
     */
    private static function entryLines(int $accountId, array $payments, array $rows): array
    {
        return [
            new LineInput($accountId, self::sum($payments, $rows)),
            ...array_map(static fn (CustomerPayment $payment): LineInput => new LineInput($payment->account_id, -$payment->amount_minor), array_values($payments)),
            ...array_map(static fn (array $row): LineInput => new LineInput($row['account_id'], -$row['amount_minor'], null, $row['memo']), $rows),
        ];
    }

    /**
     * The entry, the row, its lines and one history line.
     *
     * @param  array<int, CustomerPayment>  $payments  in id order
     * @param  list<array{account_id: int, amount_minor: int, memo: string|null}>  $rows
     */
    private function write(string $date, LedgerAccount $account, array $payments, array $rows, ?string $memo, string $requestKey): Deposit
    {
        $batch = History::batch();
        $total = self::sum($payments, $rows);
        $lines = [
            ...array_map(static fn (CustomerPayment $payment): array => ['customer_payment_id' => $payment->id, 'account_id' => $payment->account_id, 'amount_minor' => $payment->amount_minor, 'memo' => null], array_values($payments)),
            ...array_map(static fn (array $row): array => ['customer_payment_id' => null] + $row, $rows),
        ];
        $deposit = new Deposit([
            'kind' => Deposit::KIND_DEPOSIT,
            'account_id' => $account->id,
            'deposit_date' => $date,
            'amount_minor' => $total,
            'memo' => $memo,
            'returned_payment_id' => null,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole: the id the entry names is chosen first, the next after the largest. A
        // plain read, under the ledger's lock (App\Expenses\ExpenseWriter::nextId() says why).
        $deposit->id = (int) Deposit::query()->max('id') + 1;

        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $deposit->id, self::EVENT),
            $date,
            mb_substr("{$deposit->label()}, {$account->code} {$account->name}", 0, 500),
            self::SOURCE_TYPE,
            self::entryLines($account->id, $payments, $rows),
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for deposit {$deposit->id} was posted already.");
        }

        $deposit->entry_id = $entry->id;
        $deposit->save();

        foreach ($lines as $index => $line) {
            DepositLine::query()->create(['deposit_id' => $deposit->id, 'line_no' => $index + 1] + $line);
        }

        History::record(Action::DEPOSIT_RECORDED, Action::SUBJECT_DEPOSIT, $deposit->id, null, [
            'deposit_date' => $date,
            'account_id' => $account->id,
            'amount_minor' => $total,
            'entry' => $entry->number,
            'payments' => array_keys($payments),
            'lines' => array_map(static fn (array $row): array => ['account_id' => $row['account_id'], 'amount_minor' => $row['amount_minor']], $rows),
        ], $batch);

        return $deposit;
    }

    /**
     * @param  string|null  $reason  null when it is not asked about
     * @param  bool  $locked  whether void() asks, under its locks
     * @return list<Refusal>
     */
    private function voidRefusals(Deposit $deposit, string $date, ?string $reason, bool $locked): array
    {
        if ($deposit->kind === Deposit::KIND_RETURN) {
            return [
                Refusal::of(Reasons::RETURN_NOT_VOIDED, "{$deposit->label()} records that the bank took a payment back, so it is not voided. If the bank paid it again, record a new payment."),
                ...$this->checks->run(Deposit::DOCUMENT_TYPE, $deposit->id, $date, $locked),
            ];
        }

        $refusals = match (true) {
            $reason === '' => [Refusal::of(Reasons::REASON_REQUIRED, 'Give the reason for the void.')],
            $reason !== null && mb_strlen($reason) > self::REASON_LIMIT => [Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.')],
            default => [],
        };
        $through = $this->lock->closedThrough();
        $made = Dates::plain((string) $deposit->deposit_date);

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s, so a void can\'t be dated %s. Date it after %s.', Dates::words($through), Dates::words($date), Dates::words($through)));
        }

        if ($date < $made) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_DOCUMENT_DATE, sprintf('%s is dated %s. Date the void on or after it.', $deposit->label(), Dates::words($made)));
        }

        foreach ($this->returnsOf($deposit) as $return) {
            $refusals[] = Refusal::of(Reasons::DEPOSIT_HAS_RETURN, sprintf('The bank returned payment %d of %s on %s (%s), so the deposit stays as it is.', $return->returned_payment_id, $deposit->label(), Dates::words(Dates::plain((string) $return->deposit_date)), $return->label()));
        }

        return [...$refusals, ...$this->checks->run(Deposit::DOCUMENT_TYPE, $deposit->id, $date, $locked)];
    }

    /** @return list<Deposit> the returns that stand for a payment the deposit holds: every one, since a return is never voided */
    private function returnsOf(Deposit $deposit): array
    {
        return Deposit::query()->where('kind', Deposit::KIND_RETURN)
            ->whereIn('returned_payment_id', DepositLine::query()->where('deposit_id', $deposit->id)->whereNotNull('customer_payment_id')->select('customer_payment_id'))
            ->orderBy('id')->get()->all();
    }

    /**
     * The void that answers this request when one exists, as ExpenseVoids has
     * it: the one the same form made, or the deposit's when it has the same
     * date and reason. A different void of a void deposit is refused.
     *
     * @throws Refused already_void
     */
    private static function repeatOf(int $depositId, string $date, string $reason, string $requestKey): ?DocumentVoid
    {
        $byKey = DocumentVoid::query()->where('request_key', $requestKey)->sharedLock()->first();

        if ($byKey !== null) {
            if ($byKey->document_type !== Deposit::DOCUMENT_TYPE || $byKey->document_id !== $depositId) {
                throw new InvalidArgumentException('That request key was used for the void of another document.');
            }

            return $byKey;
        }

        $first = DocumentVoid::query()->where('document_type', Deposit::DOCUMENT_TYPE)->where('document_id', $depositId)->sharedLock()->first();

        if ($first === null || (Dates::plain((string) $first->void_date) === $date && $first->reason === $reason)) {
            return $first;
        }

        throw self::alreadyVoid($first);
    }

    private static function alreadyVoid(DocumentVoid $first): Refused
    {
        $reversal = LedgerEntry::query()->find($first->reversal_entry_id);

        return Refused::because(Reasons::ALREADY_VOID, sprintf('It was voided already, on %s by %s; a document is voided once.', Dates::words(Dates::plain((string) $first->void_date)), $reversal?->number), $reversal);
    }

    /** The reversal, the void's row and one history line. */
    private function writeVoid(Deposit $deposit, string $date, string $reason, string $requestKey): DocumentVoid
    {
        $batch = History::batch();
        $entryId = $deposit->entry_id;
        self::$voiding[$entryId] = true;

        try {
            $reversal = $this->reversal->reverse($entryId, $date, mb_substr("Void of {$deposit->label()}: {$reason}", 0, 500), $batch);
        } finally {
            unset(self::$voiding[$entryId]);
        }

        $void = DocumentVoid::query()->create([
            'document_type' => Deposit::DOCUMENT_TYPE,
            'document_id' => $deposit->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal_entry_id' => $reversal->id,
            'request_key' => $requestKey,
            'voided_at' => Clock::utc(),
            'voided_by' => auth()->id(),
        ]);

        History::record(Action::DEPOSIT_VOIDED, Action::SUBJECT_DEPOSIT, $deposit->id, null, [
            'void_id' => $void->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal' => $reversal->number,
        ], $batch);

        return $void;
    }
}
