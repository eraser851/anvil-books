<?php

namespace App\Banking;

use Anvil\Core\Clock;
use App\Bills\BillVoids;
use App\Expenses\ExpenseAccounts;
use App\History\Action;
use App\History\History;
use App\Invoicing\DocumentVoids;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The bank returned a customer's payment (the bank import plan's section J;
 * R14, R15, R16, R18): a check that was paid in and did not hold. From the
 * bank's own line of money out a person picks the payment, and one transaction
 *
 *  1. voids the payment, dated the bank line's date, so its invoices are owed
 *     again (DocumentVoids, with every refusal a payment's void has);
 *  2. when the payment had waited in undeposited funds, writes a deposit's row
 *     of the kind "return" as well: the void puts the money back in undeposited
 *     funds, and the return takes it from there out of the bank. The deposit
 *     it had been in stands, and still lists it;
 *  3. matches the bank's line to the line that took the money out of the bank:
 *     the void's own, or the return's.
 *
 * The payment's own match, and a statement finished since, stay as they are:
 * what they say was true.
 *
 * A PAYMENT OF BILLS the bank returned (the bills plan's section F) comes back
 * the other way, on the bank's line of money in: a check the vendor's bank
 * refused, a transfer that bounced. It never waits anywhere, so one
 * transaction voids it on the line's date, and its bills are owed again
 * (BillVoids, with every refusal a payment's void has), and matches the line to
 * the void. A check that was stopped and never reached the bank has no line
 * there: it is voided, and that is all.
 *
 * THE PASS. Two rules would refuse this void: the payment is matched or
 * reconciled at the bank (EntriesAtTheBank, whose rule the posting asks too),
 * and it is in a deposit that stands (PaymentsInDeposits). Both ask here
 * whether this very payment is being returned right now, as the ledger asks a
 * document's service whether it is voiding an entry. The answer is yes only
 * while this class is inside its call of the void, or asks DocumentVoids or
 * BillVoids why it would refuse one, and nothing outside this class can set
 * it. No other rule is passed.
 *
 * THE LOCKS are the void's own, in its order: the customer, the invoices the
 * payment paid, the payment's row, the ledger. The payment comes before the
 * ledger because a return names it by a foreign key. Everything read after
 * that is read with shared locks, since the void may have read something
 * plainly before it waited; a deposit's own row is never asked for, which its
 * void may hold while it waits for the ledger. Its entry says the same. Of a
 * payment of bills: the vendor, the payment's row, the ledger.
 *
 * ASKED FIRST. record() asks what its question asks, preview()'s checks, before
 * the transaction, writing nothing and locking nothing, so that a refusal uses
 * up no id on MySQL and MariaDB, except in a race. App\Banking\BankRecordings
 * says when it is left out, and why. The checks under the locks are the
 * authority.
 *
 * A caller that opens a transaction reads nothing before calling, and passes
 * the bank line and the payment themselves, not their ids.
 */
final class ReturnedPayments
{
    /** The kind's word in the request key (T12). */
    public const KIND = 'returned_payment';

    /** The same of a payment of bills. */
    public const KIND_OF_BILLS = 'returned_bill_payment';

    /** The reason its void keeps. */
    public const REASON = 'The bank returned this payment.';

    /** The return's entry's event: its source is the deposit's row. */
    public const EVENT = 'returned';

    /**
     * The payments being voided here at this moment: "customer_payment 5" => its entry's id. The two kinds have ids of their own, so each is known by both.
     *
     * @var array<string, int>
     */
    private static array $returning = [];

    public function __construct(
        private readonly DocumentVoids $voids,
        private readonly BillVoids $billVoids,
        private readonly BankMatches $matches,
        private readonly Posting $posting,
    ) {}

    /** Whether the void of this customer's payment is being written here right now (see the class, "The pass"). */
    public static function isReturning(int $paymentId): bool
    {
        return isset(self::$returning[DocumentVoids::CUSTOMER_PAYMENT." {$paymentId}"]);
    }

    /** The same, asked by the entry the void reverses. */
    public static function isTakingBack(int $entryId): bool
    {
        return in_array($entryId, self::$returning, true);
    }

    /**
     * Record that the bank's line is a payment it returned, or return the match
     * this form already made. The match names the return, or the void when the
     * payment had gone straight into the bank or was one of bills.
     *
     * @param  CustomerPayment|BillPayment|int  $payment  an id is a customer's payment's
     * @param  int  $attempt  the line's attempt when the form was shown (BankMatchReading::attempts())
     *
     * @throws Refused nothing was written
     */
    public function record(BankLine|int $line, CustomerPayment|BillPayment|int $payment, int $attempt): BankMatch
    {
        $line = $line instanceof BankLine ? $line : BankLine::query()->findOrFail($line);
        $payment = is_int($payment) ? CustomerPayment::query()->findOrFail($payment) : $payment;
        $key = self::requestKey($line, $payment, $attempt);
        self::judge($line, $payment);

        if (DB::transactionLevel() === 0 && $this->matches->byRequestKey($key) === null) {
            $refusals = $this->asked($line, $payment, $attempt)['refusals'];

            if ($refusals !== [] && $this->matches->byRequestKey($key) === null) {
                throw new Refused($refusals);
            }
        }

        try {
            return DB::transaction(function () use ($line, $payment, $attempt, $key): BankMatch {
                $void = $this->void($line, $payment, $key);
                $existing = $this->matches->byRequestKey($key, true);

                if ($existing !== null) {
                    return $existing;
                }

                if (! $void->wasRecentlyCreated) {
                    throw new Refused([self::returnedAlready($payment, $void)]);
                }

                $made = $payment instanceof BillPayment || $this->cameStraightIn($line, $payment, true) ? ['void', $void->id, $void->reversal_entry_id] : $this->writeReturn($line, $payment, $key);
                $money = LedgerLine::query()->where('entry_id', $made[2])->where('account_id', $line->account_id)->orderBy('line_no')->firstOrFail();

                return $this->matches->ofWhatWasMade($line, $attempt, $money, $key, ['made' => 'returned', 'document_type' => $made[0], 'document_id' => $made[1]]);
            });
        } catch (UniqueConstraintViolationException|InvalidArgumentException $again) {
            // The line's form was sent before, or at the same moment, perhaps with another payment picked: the first answers.
            return $this->matches->byRequestKey($key) ?? throw $again;
        }
    }

    /**
     * What record() would do with this form now, writing nothing and locking
     * nothing: every refusal, and, when there is none, the lines it would post,
     * those of the void and those of the return (none when the payment went
     * straight into the bank or was one of bills). For the question asked before it.
     *
     * @return array{refusals: list<Refusal>, void: list<LineInput>, return: list<LineInput>}|null null when this form was recorded already
     */
    public function preview(BankLine $line, CustomerPayment|BillPayment $payment, int $attempt): ?array
    {
        try {
            self::judge($line, $payment);
        } catch (Refused $refused) {
            return ['refusals' => $refused->refusals(), 'void' => [], 'return' => []];
        }

        return $this->matches->byRequestKey(self::requestKey($line, $payment, $attempt)) !== null ? null : $this->asked($line, $payment, $attempt);
    }

    /**
     * preview(), of a line and a payment that judge() let through and that were not recorded yet.
     *
     * @return array{refusals: list<Refusal>, void: list<LineInput>, return: list<LineInput>}
     */
    private function asked(BankLine $line, CustomerPayment|BillPayment $payment, int $attempt): array
    {
        $date = Dates::plain($line->line_date);
        $void = DocumentVoid::query()->where('document_type', self::typeOf($payment))->where('document_id', $payment->id)->first();
        $return = [];

        if ($void !== null) {
            // record() reads a void of the same date and reason as its own, and then finds that it is not.
            $refusals = Dates::plain((string) $void->void_date) === $date && $void->reason === self::REASON
                ? [self::returnedAlready($payment, $void)]
                : $this->voidRefusals($payment, $date);
        } elseif ($payment instanceof BillPayment) {
            $refusals = self::passing($payment, fn (): array => $this->voidRefusals($payment, $date));
        } else {
            $refusals = self::passing($payment, fn (): array => $this->voidRefusals($payment, $date));

            try {
                if (! $this->cameStraightIn($line, $payment, false)) {
                    // What it would be called makes no difference to a rule. The void has said already what it refuses for the same reason (its date is the same).
                    $entry = self::entryOf($line, $payment, 0, '');
                    $return = $entry->lines;
                    $said = array_column($refusals, 'reason');
                    array_push($refusals, ...array_filter($this->posting->refusals($entry), static fn (Refusal $refusal): bool => ! in_array($refusal->reason, $said, true)));
                }
            } catch (Refused $refused) {
                array_push($refusals, ...$refused->refusals());
            }
        }

        array_push($refusals, ...$this->matches->refusalsFrom($line, $attempt));

        return $refusals === [] ? ['refusals' => [], 'void' => Reversal::lines((int) $payment->entry_id), 'return' => $return] : ['refusals' => $refusals, 'void' => [], 'return' => []];
    }

    private static function requestKey(BankLine $line, CustomerPayment|BillPayment $payment, int $attempt): string
    {
        return BankRecordings::requestKey($line->id, $payment instanceof BillPayment ? self::KIND_OF_BILLS : self::KIND, $attempt);
    }

    /** What a void calls the payment. */
    private static function typeOf(CustomerPayment|BillPayment $payment): string
    {
        return $payment instanceof BillPayment ? BillPayment::DOCUMENT_TYPE : DocumentVoids::CUSTOMER_PAYMENT;
    }

    /** "Payment 15", "Bill payment 4" */
    private static function nameOf(CustomerPayment|BillPayment $payment): string
    {
        return $payment instanceof BillPayment ? $payment->label() : "Payment {$payment->id}";
    }

    /** @return list<Refusal> why its void on this date would be refused */
    private function voidRefusals(CustomerPayment|BillPayment $payment, string $date): array
    {
        return $payment instanceof BillPayment ? $this->billVoids->refusalsOn($payment, $date, self::REASON) : $this->voids->refusals(DocumentVoids::CUSTOMER_PAYMENT, $payment->id, $date);
    }

    private static function returnedAlready(CustomerPayment|BillPayment $payment, DocumentVoid $void): Refusal
    {
        return Refusal::of(Reasons::ALREADY_VOID, sprintf('%s was voided already, on %s. If this line of the bank\'s is its return, match the line to that.', self::nameOf($payment), Dates::words(Dates::plain((string) $void->void_date))));
    }

    /**
     * What the two rows, which never change, say already.
     *
     * @throws Refused
     */
    private static function judge(BankLine $line, CustomerPayment|BillPayment $payment): void
    {
        $bank = sprintf('The bank\'s line of %s', Dates::words(Dates::plain($line->line_date)));
        $ofBills = $payment instanceof BillPayment;

        if ($ofBills ? $line->amount_minor <= 0 : $line->amount_minor >= 0) {
            throw Refused::because(Reasons::RECORDED_WRONG_WAY, $ofBills ? "{$bank} is money out. A payment of bills is returned by a line of money in." : "{$bank} is money in. A payment is returned by a line of money out.");
        }

        if ($payment->amount_minor !== abs($line->amount_minor)) {
            throw Refused::because(Reasons::RETURN_AMOUNT_DIFFERS, "{$bank} is for {$line->amount()->formatUnsigned()}, and ".lcfirst(self::nameOf($payment))." is of {$payment->amount()->format()}. Choose the payment of that amount.");
        }

        if ($ofBills && $payment->account_id !== $line->account_id) {
            $names = self::namesOf($payment->account_id, $line->account_id);

            throw Refused::because(Reasons::RETURN_OF_ANOTHER_ACCOUNT, "{$payment->label()} was paid from {$names[$payment->account_id]}, and the bank's line is on {$names[$line->account_id]}. A payment of bills is returned into the account it was paid from.");
        }
    }

    /** @return array<int, string> "1010 Checking", by account id */
    private static function namesOf(int $one, int $other): array
    {
        return LedgerAccount::query()->whereIn('id', [$one, $other])->get()->keyBy('id')->map(static fn (LedgerAccount $account): string => "{$account->code} {$account->name}")->all();
    }

    /** The payment's void, past the two rules. */
    private function void(BankLine $line, CustomerPayment|BillPayment $payment, string $key): DocumentVoid
    {
        $date = Dates::plain($line->line_date);

        return self::passing($payment, fn (): DocumentVoid => $payment instanceof BillPayment
            ? $this->billVoids->voidPayment($payment, $date, self::REASON, $key)
            : $this->voids->voidPayment($payment, $date, self::REASON, $key));
    }

    /**
     * The void, or the question of it, past the two rules, and past them for no longer than this.
     *
     * @template T
     *
     * @param  Closure(): T  $void
     * @return T
     */
    private static function passing(CustomerPayment|BillPayment $payment, Closure $void): mixed
    {
        $name = self::typeOf($payment)." {$payment->id}";
        self::$returning[$name] = (int) $payment->entry_id;

        try {
            return $void();
        } finally {
            unset(self::$returning[$name]);
        }
    }

    /**
     * Whether the payment went straight into the bank, on the line's account.
     * If not, it waited, and a deposit that stands took it to that account.
     *
     * @param  bool  $locked  whether the ledger is held, and what decides is to be read with shared locks
     *
     * @throws Refused it went into another account, or never to the bank
     */
    private function cameStraightIn(BankLine $line, CustomerPayment $payment, bool $locked): bool
    {
        if ($payment->account_id === $line->account_id) {
            return true;
        }

        [$deposit] = PaymentsInDeposits::holding($payment->id, $locked);
        $first = $deposit === null ? null : self::bankLineOf($deposit, $locked);

        if ($first === null && ! in_array(LedgerAccount::query()->whereKey($payment->account_id)->value('subtype'), ExpenseAccounts::MONEY_SUBTYPES, true)) {
            throw Refused::because(Reasons::RETURN_NOT_DEPOSITED, "Payment {$payment->id} is in no deposit that stands, so by the books it never reached the bank. Record its deposit first, or void the payment.");
        }

        $into = $first === null ? $payment->account_id : $first->account_id;

        if ($into !== $line->account_id) {
            $names = self::namesOf($into, $line->account_id);

            throw Refused::because(Reasons::RETURN_OF_ANOTHER_ACCOUNT, "Payment {$payment->id} went into {$names[$into]}, and the bank's line is on {$names[$line->account_id]}. A payment is returned out of the account it went into.");
        }

        $deposited = Dates::plain((string) $first?->entry_date);

        if (Dates::plain($line->line_date) < $deposited) {
            throw Refused::because(Reasons::RETURN_BEFORE_DEPOSIT, sprintf('Payment %d is in deposit %d of %s, after the bank\'s line of %s. Choose another payment.', $payment->id, $deposit, Dates::words($deposited), Dates::words(Dates::plain($line->line_date))));
        }

        return false;
    }

    /** The line of a deposit's entry that put the money in the bank: always its first. */
    private static function bankLineOf(int $deposit, bool $locked): LedgerLine
    {
        $lock = static fn (Builder $query): Builder => $locked ? $query->sharedLock() : $query;
        $entry = $lock(LedgerEntry::query()->where('source_type', Deposits::SOURCE_TYPE)->where('source_id', $deposit)->where('source_event', Deposits::EVENT))->firstOrFail();

        return $lock(LedgerLine::query()->where('entry_id', $entry->id)->where('line_no', 1))->firstOrFail();
    }

    /** The return's entry: what writeReturn() posts, and what preview() judges and shows. */
    private static function entryOf(BankLine $line, CustomerPayment $payment, int $return, string $memo): EntryInput
    {
        return new EntryInput(new Source(Deposits::SOURCE_TYPE, $return, self::EVENT), Dates::plain($line->line_date), $memo, Deposits::SOURCE_TYPE, [
            new LineInput($line->account_id, -$payment->amount_minor), new LineInput($payment->account_id, $payment->amount_minor),
        ]);
    }

    /**
     * The return (R14): the bank's account down by the payment, as line 1, and
     * undeposited funds up by it, on the bank line's date; the row, its one
     * line, and one history line.
     *
     * @return array{0: string, 1: int, 2: int} what the match names it by, its id and its entry's
     */
    private function writeReturn(BankLine $line, CustomerPayment $payment, string $key): array
    {
        $batch = History::batch();
        $date = Dates::plain($line->line_date);
        $account = LedgerAccount::query()->findOrFail($line->account_id);
        $customer = (string) Contact::query()->whereKey($payment->contact_id)->value('name');
        [$from] = PaymentsInDeposits::holding($payment->id, true);

        $return = new Deposit([
            'kind' => Deposit::KIND_RETURN,
            'account_id' => $line->account_id,
            'deposit_date' => $date,
            'amount_minor' => $payment->amount_minor,
            'memo' => null,
            'returned_payment_id' => $payment->id,
            'request_key' => $key,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole, its id chosen first (Deposits::write() says why). A plain read here may be
        // older than the last deposit, and a locking one would ask for its row, which its void may hold while it waits
        // for the ledger. Every deposit has an entry that names it, so the last id is read from those as well.
        $last = LedgerEntry::query()->where('source_type', Deposits::SOURCE_TYPE)->orderByDesc('source_id')->sharedLock()->value('source_id');
        $return->id = max((int) $last, (int) Deposit::query()->max('id')) + 1;

        $entry = $this->posting->post(self::entryOf($line, $payment, $return->id, mb_substr("{$return->label()}, {$account->code} {$account->name}, payment {$payment->id} from {$customer}", 0, 500)), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for return {$return->id} was posted already.");
        }

        $return->entry_id = $entry->id;
        $return->save();
        DepositLine::query()->create(['deposit_id' => $return->id, 'line_no' => 1, 'customer_payment_id' => null, 'account_id' => $payment->account_id, 'amount_minor' => $payment->amount_minor, 'memo' => null]);

        History::record(Action::DEPOSIT_RETURNED, Action::SUBJECT_DEPOSIT, $return->id, null, [
            'deposit_date' => $date,
            'account_id' => $line->account_id,
            'amount_minor' => $payment->amount_minor,
            'entry' => $entry->number,
            'payment' => $payment->id,
            'deposit' => $from,
        ], $batch);

        return [Deposit::DOCUMENT_TYPE, $return->id, $entry->id];
    }
}
