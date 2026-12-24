<?php

namespace App\Banking;

use Anvil\Core\Clock;
use App\Expenses\ExpenseAccounts;
use App\History\Action;
use App\History\History;
use App\Invoicing\DocumentVoids;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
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
 * THE PASS. Two rules would refuse this void: the payment is matched or
 * reconciled at the bank (EntriesAtTheBank, whose rule the posting asks too),
 * and it is in a deposit that stands (PaymentsInDeposits). Both ask here
 * whether this very payment is being returned right now, as the ledger asks a
 * document's service whether it is voiding an entry. The answer is yes only
 * while record() is inside its call of the void, and nothing outside this
 * class can set it. No other rule is passed.
 *
 * THE LOCKS are the void's own, in its order: the customer, the invoices the
 * payment paid, the payment's row, the ledger. The payment comes before the
 * ledger because a return names it by a foreign key. Everything read after
 * that is read with shared locks, since the void may have read something
 * plainly before it waited; a deposit's own row is never asked for, which its
 * void may hold while it waits for the ledger. Its entry says the same.
 *
 * A caller that opens a transaction reads nothing before calling, and passes
 * the bank line and the payment themselves, not their ids.
 */
final class ReturnedPayments
{
    /** The kind's word in the request key (T12). */
    public const KIND = 'returned_payment';

    /** The reason its void keeps. */
    public const REASON = 'The bank returned this payment.';

    /** The return's entry's event: its source is the deposit's row. */
    public const EVENT = 'returned';

    /**
     * The payments being voided here at this moment: payment id => its entry's id.
     *
     * @var array<int, int>
     */
    private static array $returning = [];

    public function __construct(
        private readonly DocumentVoids $voids,
        private readonly BankMatches $matches,
        private readonly Posting $posting,
    ) {}

    /** Whether the void of this payment is being written here right now (see the class, "The pass"). */
    public static function isReturning(int $paymentId): bool
    {
        return isset(self::$returning[$paymentId]);
    }

    /** The same, asked by the entry the void reverses. */
    public static function isTakingBack(int $entryId): bool
    {
        return in_array($entryId, self::$returning, true);
    }

    /**
     * Record that the bank's line is a payment it returned, or return the match
     * this form already made. The match names the return, or the void when the
     * payment had gone straight into the bank.
     *
     * @param  int  $attempt  the line's attempt when the form was shown (BankMatchReading::attempts())
     *
     * @throws Refused nothing was written
     */
    public function record(BankLine|int $line, CustomerPayment|int $payment, int $attempt): BankMatch
    {
        $line = $line instanceof BankLine ? $line : BankLine::query()->findOrFail($line);
        $payment = $payment instanceof CustomerPayment ? $payment : CustomerPayment::query()->findOrFail($payment);
        $key = BankRecordings::requestKey($line->id, self::KIND, $attempt);
        self::judge($line, $payment);

        try {
            return DB::transaction(function () use ($line, $payment, $attempt, $key): BankMatch {
                $void = $this->void($line, $payment, $key);
                $existing = $this->matches->byRequestKey($key, true);

                if ($existing !== null) {
                    return $existing;
                }

                if (! $void->wasRecentlyCreated) {
                    throw Refused::because(Reasons::ALREADY_VOID, sprintf('Payment %d was voided already, on %s. If this line of the bank\'s is its return, match the line to that.', $payment->id, Dates::words(Dates::plain((string) $void->void_date))));
                }

                $made = $this->cameStraightIn($line, $payment) ? ['void', $void->id, $void->reversal_entry_id] : $this->writeReturn($line, $payment, $key);
                $money = LedgerLine::query()->where('entry_id', $made[2])->where('account_id', $line->account_id)->orderBy('line_no')->firstOrFail();

                return $this->matches->ofWhatWasMade($line, $attempt, $money, $key, ['made' => 'returned', 'document_type' => $made[0], 'document_id' => $made[1]]);
            });
        } catch (UniqueConstraintViolationException|InvalidArgumentException $again) {
            // The line's form was sent before, or at the same moment, perhaps with another payment picked: the first answers.
            return $this->matches->byRequestKey($key) ?? throw $again;
        }
    }

    /**
     * What the two rows, which never change, say already.
     *
     * @throws Refused
     */
    private static function judge(BankLine $line, CustomerPayment $payment): void
    {
        $bank = sprintf('The bank\'s line of %s', Dates::words(Dates::plain($line->line_date)));

        if ($line->amount_minor >= 0) {
            throw Refused::because(Reasons::RECORDED_WRONG_WAY, "{$bank} is money in. A payment is returned by a line of money out.");
        }

        if ($payment->amount_minor !== -$line->amount_minor) {
            throw Refused::because(Reasons::RETURN_AMOUNT_DIFFERS, "{$bank} is for {$line->amount()->formatUnsigned()}, and payment {$payment->id} is of {$payment->amount()->format()}. Choose the payment of that amount.");
        }
    }

    /** The payment's void, past the two rules, and past them for no longer than this. */
    private function void(BankLine $line, CustomerPayment $payment, string $key): DocumentVoid
    {
        self::$returning[$payment->id] = (int) $payment->entry_id;

        try {
            return $this->voids->voidPayment($payment, Dates::plain($line->line_date), self::REASON, $key);
        } finally {
            unset(self::$returning[$payment->id]);
        }
    }

    /**
     * Whether the payment went straight into the bank, on the line's account.
     * If not, it waited, and a deposit that stands took it to that account.
     *
     * @throws Refused it went into another account, or never to the bank
     */
    private function cameStraightIn(BankLine $line, CustomerPayment $payment): bool
    {
        if ($payment->account_id === $line->account_id) {
            return true;
        }

        [$deposit] = PaymentsInDeposits::holding($payment->id, true);
        $first = $deposit === null ? null : $this->bankLineOf($deposit);

        if ($first === null && ! in_array(LedgerAccount::query()->whereKey($payment->account_id)->value('subtype'), ExpenseAccounts::MONEY_SUBTYPES, true)) {
            throw Refused::because(Reasons::RETURN_NOT_DEPOSITED, "Payment {$payment->id} is in no deposit that stands, so by the books it never reached the bank. Record its deposit first, or void the payment.");
        }

        $into = $first === null ? $payment->account_id : $first->account_id;

        if ($into !== $line->account_id) {
            $names = LedgerAccount::query()->whereIn('id', [$into, $line->account_id])->get()->keyBy('id')->map(static fn (LedgerAccount $account): string => "{$account->code} {$account->name}");

            throw Refused::because(Reasons::RETURN_OF_ANOTHER_ACCOUNT, "Payment {$payment->id} went into {$names[$into]}, and the bank's line is on {$names[$line->account_id]}. A payment is returned out of the account it went into.");
        }

        $deposited = Dates::plain((string) $first?->entry_date);

        if (Dates::plain($line->line_date) < $deposited) {
            throw Refused::because(Reasons::RETURN_BEFORE_DEPOSIT, sprintf('Payment %d is in deposit %d of %s, after the bank\'s line of %s. Choose another payment.', $payment->id, $deposit, Dates::words($deposited), Dates::words(Dates::plain($line->line_date))));
        }

        return false;
    }

    /** The line of a deposit's entry that put the money in the bank: always its first. */
    private function bankLineOf(int $deposit): LedgerLine
    {
        $entry = LedgerEntry::query()->where('source_type', Deposits::SOURCE_TYPE)->where('source_id', $deposit)->where('source_event', Deposits::EVENT)->sharedLock()->firstOrFail();

        return LedgerLine::query()->where('entry_id', $entry->id)->where('line_no', 1)->sharedLock()->firstOrFail();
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

        $entry = $this->posting->post(new EntryInput(
            new Source(Deposits::SOURCE_TYPE, $return->id, self::EVENT),
            $date,
            mb_substr("{$return->label()}, {$account->code} {$account->name}, payment {$payment->id} from {$customer}", 0, 500),
            Deposits::SOURCE_TYPE,
            [new LineInput($line->account_id, -$payment->amount_minor), new LineInput($payment->account_id, $payment->amount_minor)],
        ), [], $batch);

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
