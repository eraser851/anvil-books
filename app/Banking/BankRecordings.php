<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Bills\BillPayments;
use App\Bills\OpenBillNotices;
use App\Bills\VendorCreditRefunds;
use App\Expenses\ExpenseForms;
use App\Expenses\Expenses;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankRule;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use App\Models\Transfer;
use App\Models\VendorCreditRefund;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Recording from a bank line what the books do not have yet (the bank import
 * plan's section E, "Record as"): an expense, a vendor's refund, a transfer, a
 * sales tax payment, a customer's payment, a refund to a customer, a deposit, a
 * payment of bills or a vendor's refund of a credit (RecordAs), and in the same
 * step the match that says the two are one.
 *
 * Nothing here posts. The document is recorded by the service that always
 * records its kind, with the same form, the same refusals and the same entry;
 * then BankMatches writes the match, made "recorded", naming the document.
 *
 * What the form may not say otherwise is the bank's: the amount and the
 * account. Both are filled in from the line, and a form that gives another is
 * refused. The date starts as the bank's and may be earlier; it is never later,
 * except that a line dated in closed books is recorded on the first open date.
 * Of a transfer only this account's side is matched: the other waits for the
 * other account's own line.
 *
 * ONE TRANSACTION, and its order (the caller's when one is open; a caller that
 * opens one reads nothing before calling, and passes the bank line itself, not
 * its id):
 *
 *  1. The kind's own service, first: nothing is read before it. It takes its
 *     locks in its own order, the ledger's last, and refuses or records.
 *       an expense            the contact, the expense it copies, the ledger
 *       a vendor's refund     the contact, the expense it refunds, the ledger
 *       a transfer            the ledger
 *       a sales tax payment   the contact, the ledger
 *       a customer's payment  the contact, its invoices by id, the ledger
 *       a refund to a customer  the contact, the ledger
 *       a deposit             its payments by id, the ledger
 *       a payment of bills    the contact, its bills by id, the voided payment
 *                             it copies, the ledger
 *       a vendor's refund of a credit  the contact, the payments and the
 *                             credits it draws on by id, the ledger
 *  2. With the ledger held by it: the match this form already made, if any,
 *     is the answer.
 *  3. The amount and the date of what was recorded, against the line; and,
 *     when a rule suggested it, that the rule is there and was not undone on
 *     this line. Read with shared locks, as the match's own rows are.
 *  4. The match, by the rules every match keeps: the line counts, is in no
 *     standing match, and is as the form saw it.
 *
 * A refusal at any step rolls all of it back: no document without its match.
 * (A receipt's file may stay in the store with no row, as
 * App\Expenses\Receipts says; it is harmless.)
 *
 * ASKED FIRST (R30). MySQL and MariaDB do not give back the ids of rows rolled
 * back, so a refusal at step 3 or 4 would use up the ids of the entry, its
 * lines and the rest that step 1 wrote (not the document's own, which is
 * chosen). So record() asks first, before the transaction, what the question
 * asks: preview()'s checks, which write nothing and lock nothing. A refusal
 * then uses no id, except in a race: the checks under the locks are the
 * authority, and stay as they are.
 *
 * The first asking is left out when this form's match is there already, which
 * is the answer (step 2); and it is not believed when that match has come by
 * the time it refuses: the same form sent at the same moment has just been
 * recorded, and its own match would be read as "matched already". It is left
 * out inside a caller's transaction too, where on MySQL a plain read before
 * the locks would hide from step 2 on what was written while it waited.
 *
 * The bank line is read before the transaction. Its row never changes; what
 * may, whether it counts and is matched, is asked in step 4.
 *
 * THE REQUEST KEY is not the form's to choose: it is made from the line, the
 * kind and the attempt, which is how many matches of the line had been taken
 * off when the form was shown (T12, R11). So a form sent twice records once,
 * a form of an earlier attempt is refused, and once a match is taken off the
 * line can be recorded again.
 *
 * WHAT A RULE SUGGESTED (BankRuleSuggestions) is recorded here too, by a
 * person, one line or several, and the match names the rule. The form is sent
 * whole, so what is recorded is what the person saw: a rule changed, moved or
 * removed since changes nothing in it.
 *
 * AN EXPENSE THAT MAY PAY A BILL. preview() of an expense says when its vendor
 * has open bills, or, while none is chosen, when the one vendor whose name is
 * in the bank's words has (App\Bills\OpenBillNotices). It stops nothing.
 */
final class BankRecordings
{
    public function __construct(
        private readonly Expenses $expenses,
        private readonly VendorRefunds $vendorRefunds,
        private readonly Transfers $transfers,
        private readonly SalesTaxPayments $taxPayments,
        private readonly CustomerPayments $payments,
        private readonly CustomerRefunds $refunds,
        private readonly Deposits $deposits,
        private readonly BillPayments $billPayments,
        private readonly VendorCreditRefunds $creditRefunds,
        private readonly OpenBillNotices $openBills,
        private readonly BankMatches $matches,
        private readonly BankMatchReading $reading,
        private readonly Lock $lock,
    ) {}

    /** The request key of what is recorded from a line: the document's and its match's (T12). */
    public static function requestKey(int $bankLineId, string $kind, int $attempt): string
    {
        return substr(hash('sha256', "bank-line|{$bankLineId}|{$kind}|{$attempt}"), 0, 32);
    }

    /**
     * Record a bank line, or return the match this form already made (taken
     * off since or not). Its document_type and document_id name what was
     * recorded.
     *
     * @param  array<string, mixed>  $fields  the kind's own form, as its service takes it; the amount, the account and the date may be left out
     * @param  int  $attempt  the line's attempt when the form was shown (BankMatchReading::attempts())
     * @param  int|null  $rule  the bank rule that filled in the form, none when a person did
     *
     * @throws Refused nothing was written
     */
    public function record(BankLine|int $line, RecordAs $kind, array $fields, int $attempt, ?int $rule = null): BankMatch
    {
        $line = $line instanceof BankLine ? $line : BankLine::query()->findOrFail($line);
        $fields = self::withTheBanks($line, $kind, $fields);
        $key = self::requestKey($line->id, $kind->value, $attempt);

        if (DB::transactionLevel() === 0 && $this->matches->byRequestKey($key) === null) {
            $refusals = $this->asked($line, $kind, $fields, $attempt, $rule)['refusals'];

            if ($refusals !== [] && $this->matches->byRequestKey($key) === null) {
                throw new Refused($refusals);
            }
        }

        try {
            return DB::transaction(function () use ($line, $kind, $fields, $attempt, $key, $rule): BankMatch {
                $document = $this->write($kind, $fields, $key);
                $existing = $this->matches->byRequestKey($key, true);

                if ($existing !== null) {
                    return $existing;
                }

                if (! $document->wasRecentlyCreated) {
                    throw new LogicException("{$kind->name()} has the request key of bank line {$line->id}, but no match has it.");
                }

                $money = LedgerLine::query()->where('entry_id', $document->entry_id)->where('account_id', $line->account_id)->orderBy('line_no')->firstOrFail();
                $refusals = [...self::amount($line, $kind, $money->amount_minor), ...$this->date($line, Dates::plain($money->entry_date)), ...$this->rule($line, $rule, true)];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->matches->ofWhatWasMade($line, $attempt, $money, $key, ['made' => 'recorded', 'document_type' => self::documentType($document), 'document_id' => $document->id] + ($rule === null ? [] : ['rule_id' => $rule]));
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->matches->byRequestKey($key) ?? throw $collision;
        }
    }

    /**
     * What record() would do with this form now, writing nothing and locking
     * nothing: every refusal, and, when there is none, the lines the document's
     * entry would post, in its order. For the question asked before it; record()
     * asks the same itself, then checks again under its locks.
     *
     * The refusals and the lines of the document are the kind's own service's
     * to say (its preview()). The bank's are asked here, of the line that would
     * be matched.
     *
     * notices: what the person should know before saying yes, in sentences, none
     * when it is refused: the kind's own service's, and of an expense the open
     * bills it may be paying.
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>, lines: list<LineInput>, notices: list<string>}|null null when this form was recorded already
     */
    public function preview(BankLine $line, RecordAs $kind, array $fields, int $attempt, ?int $rule = null): ?array
    {
        try {
            $fields = self::withTheBanks($line, $kind, $fields);
        } catch (Refused $refused) {
            return ['refusals' => $refused->refusals(), 'lines' => [], 'notices' => []];
        }

        if ($this->matches->byRequestKey(self::requestKey($line->id, $kind->value, $attempt)) !== null) {
            return null;
        }

        $asked = $this->asked($line, $kind, $fields, $attempt, $rule);

        // Read for the question alone: record() asks the same and says nothing of it, and a list of lines is recorded one by one.
        return $kind === RecordAs::Expense && $asked['refusals'] === [] ? ['notices' => $this->openBillsOf($line, $fields)] + $asked : $asked;
    }

    /**
     * preview(), of a form that has the bank's amount, account and date in it and was not recorded yet.
     *
     * @param  array<string, mixed>  $fields
     * @return array{refusals: list<Refusal>, lines: list<LineInput>, notices: list<string>}
     */
    private function asked(BankLine $line, RecordAs $kind, array $fields, int $attempt, ?int $rule): array
    {
        $asked = match ($kind) {
            RecordAs::Expense => $this->expenses->preview($fields),
            RecordAs::VendorRefund => $this->vendorRefunds->preview($fields),
            RecordAs::Transfer => $this->transfers->preview($fields),
            RecordAs::SalesTaxPayment => $this->taxPayments->preview($fields),
            RecordAs::CustomerPayment => $this->payments->preview($fields),
            RecordAs::CustomerRefund => $this->refunds->preview(self::customerOf($fields), $fields),
            RecordAs::Deposit => $this->deposits->preview($fields),
            RecordAs::BillPayment => $this->billPayments->preview($fields),
            RecordAs::VendorCreditRefund => $this->creditRefunds->preview($fields),
        };
        ['refusals' => $refusals, 'lines' => $lines] = $asked;

        // The line that would be matched: the first on the bank's account, as record() picks it.
        $money = array_values(array_filter($lines, static fn (LineInput $input): bool => $input->account === $line->account_id))[0] ?? null;
        $date = trim((string) $fields[$kind->dateField()]);
        array_push(
            $refusals,
            ...($money === null ? [] : self::amount($line, $kind, $money->amountMinor)),
            ...(Dates::isDate($date) ? $this->date($line, $date) : []),
            ...$this->rule($line, $rule, false),
            ...$this->matches->refusalsFrom($line, $attempt),
        );

        if ($refusals !== []) {
            return ['refusals' => $refusals, 'lines' => [], 'notices' => []];
        }

        return ['refusals' => [], 'lines' => $lines, 'notices' => $asked['notices'] ?? []];
    }

    /** What the expense may be paying: the open bills of the vendor chosen, or of the one the bank names. @param array<string, mixed> $fields @return list<string> */
    private function openBillsOf(BankLine $line, array $fields): array
    {
        $date = trim((string) $fields[RecordAs::Expense->dateField()]);
        $vendor = ExpenseForms::id($fields['contact_id'] ?? null);
        $open = $vendor === null
            ? $this->openBills->inTheWords((string) $line->description, $date)
            : $this->openBills->of(Contact::query()->findOrFail($vendor), $date);

        return $open === null ? [] : [$open->atTheBank()];
    }

    /**
     * Record several bank lines: "Record these 6". Each is a form of its own,
     * with its own checks, key and transaction, one after the other, so no
     * transaction names two contacts out of order; one that is refused leaves
     * the rest as they are. The answers are in the order and under the keys
     * given, so the page can say how many were recorded and which were not. The
     * same list sent again answers with the first matches. Not to be called
     * inside a transaction: that would make them one.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{bank_line: int, kind: string, fields: array<string, mixed>, attempt: int, rule?: int|null}>  $forms  as SuggestedRecording::form() gives one
     * @return array<TKey, ConfirmedMatch>
     */
    public function recordEach(array $forms): array
    {
        return array_map(function (array $form): ConfirmedMatch {
            try {
                $line = BankLine::query()->find($form['bank_line']) ?? throw Refused::because(Reasons::BANK_LINE_NOT_COUNTED, 'One of the bank\'s lines chosen is not in the books. Look at the list again.');

                return new ConfirmedMatch($this->record($line, RecordAs::from($form['kind']), $form['fields'], $form['attempt'], $form['rule'] ?? null));
            } catch (Refused $refused) {
                return new ConfirmedMatch(null, $refused);
            }
        }, $forms);
    }

    /**
     * The date a form for the line starts with: the bank's, or the first open
     * date when the bank's is in closed books. It reads the lock date, so a
     * page asks it, never a caller about to record in its own transaction.
     */
    public function startingDate(BankLine $line): string
    {
        $bank = Dates::plain($line->line_date);

        return $this->lock->isOpen($bank) ? $bank : (string) $this->lock->firstOpenDate();
    }

    /**
     * What a form for the line starts with, beside what the person has still to
     * say: the bank's amount, account and date, its words as the memo, its
     * check number, and the method the two suggest. A page fills it in; all but
     * the amount and the account may be changed. A file's words may be longer
     * than a memo, so the memo starts with as many as one holds.
     *
     * @return array<string, mixed>
     */
    public function startingForm(BankLine $line, RecordAs $kind): array
    {
        return $this->startingForms($line->account_id)($line, $kind);
    }

    /**
     * startingForm() for many lines of one account: what it reads is read once, here.
     *
     * @return Closure(BankLine, RecordAs): array<string, mixed>
     */
    public function startingForms(int $accountId): Closure
    {
        $card = LedgerAccount::query()->whereKey($accountId)->value('subtype') === 'credit_card';
        $through = $this->lock->closedThrough();
        $first = (string) $this->lock->firstOpenDate();

        return static function (BankLine $line, RecordAs $kind) use ($card, $through, $first): array {
            $bank = Dates::plain($line->line_date);
            $form = self::withTheBanks($line, $kind, [$kind->dateField() => $through === null || $bank > $through ? $bank : $first, 'memo' => mb_substr((string) $line->description, 0, ExpenseForms::MEMO_LIMIT)]);

            return match ($kind) {
                RecordAs::Deposit => $form,
                RecordAs::Transfer => $form + ['reference' => $line->check_number],
                default => $form + ['method' => $line->check_number !== null ? 'check' : ($card ? 'card' : 'other'), 'reference' => $line->check_number],
            };
        };
    }

    /** What a void calls the document, which is how the match names it. */
    private static function documentType(Expense|Transfer|CustomerPayment|CustomerRefund|Deposit|BillPayment|VendorCreditRefund $document): string
    {
        return match (true) {
            $document instanceof CustomerPayment => DocumentVoids::CUSTOMER_PAYMENT,
            $document instanceof CustomerRefund => DocumentVoids::CUSTOMER_REFUND,
            default => $document::DOCUMENT_TYPE,
        };
    }

    /** A refund takes its customer beside the form; 0 is no contact, which it refuses in its own words. @param array<string, mixed> $fields */
    private static function customerOf(array $fields): int
    {
        return SettlementForms::integer($fields['contact_id'] ?? null) ?? 0;
    }

    /** @param array<string, mixed> $fields */
    private function write(RecordAs $kind, array $fields, string $key): Expense|Transfer|CustomerPayment|CustomerRefund|Deposit|BillPayment|VendorCreditRefund
    {
        return match ($kind) {
            RecordAs::Expense => $this->expenses->record($fields, $key),
            RecordAs::VendorRefund => $this->vendorRefunds->record($fields, $key),
            RecordAs::Transfer => $this->transfers->record($fields, $key),
            RecordAs::SalesTaxPayment => $this->taxPayments->record($fields, $key),
            RecordAs::CustomerPayment => $this->payments->record($fields, $key),
            RecordAs::CustomerRefund => $this->refunds->pay(self::customerOf($fields), $fields, $key),
            RecordAs::Deposit => $this->deposits->record($fields, $key),
            RecordAs::BillPayment => $this->billPayments->record($fields, $key),
            RecordAs::VendorCreditRefund => $this->creditRefunds->record($fields, $key),
        };
    }

    /**
     * The form with the bank's amount, account and date in it.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     *
     * @throws Refused the kind goes the other way, or the form says another amount or account
     */
    private static function withTheBanks(BankLine $line, RecordAs $kind, array $fields): array
    {
        if (! $kind->fits($line->amount_minor)) {
            throw Refused::because(Reasons::RECORDED_WRONG_WAY, sprintf('%s can\'t be recorded from the bank\'s line of %s for %s, which is money %s.', $kind->name(), Dates::words(Dates::plain($line->line_date)), $line->amount()->formatSigned(), $line->amount_minor < 0 ? 'out' : 'in'));
        }

        $accountField = $kind !== RecordAs::Transfer ? 'account_id' : ($line->amount_minor < 0 ? 'from_account_id' : 'to_account_id');
        $refusals = [];

        if (self::saysOtherwise($fields['amount_minor'] ?? null, abs($line->amount_minor))) {
            $refusals[] = self::otherAmount($line);
        }

        if (self::saysOtherwise($fields[$accountField] ?? null, $line->account_id)) {
            $account = LedgerAccount::query()->find($line->account_id);
            $refusals[] = Refusal::of(Reasons::RECORDED_ACCOUNT_DIFFERS, "The bank's line is on {$account?->code} {$account?->name}, so what is recorded from it is on that account.");
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }

        $date = $fields[$kind->dateField()] ?? null;

        return [
            'amount_minor' => abs($line->amount_minor),
            $accountField => $line->account_id,
            $kind->dateField() => $date === null || $date === '' ? Dates::plain($line->line_date) : $date,
        ] + $fields;
    }

    private static function saysOtherwise(mixed $given, int $banks): bool
    {
        return $given !== null && $given !== '' && SettlementForms::integer($given) !== $banks;
    }

    private static function otherAmount(BankLine $line, ?string $has = null): Refusal
    {
        return Refusal::of(Reasons::RECORDED_AMOUNT_DIFFERS, sprintf('The bank\'s line is for %s, and %s. Record what the bank shows; a difference, such as a fee, is a line of its own.', $line->amount()->formatUnsigned(), $has ?? 'the form says another amount'));
    }

    /** A deposit and a sales tax payment work out their own total, so the amount is judged by the money line posted, or that would be. @return list<Refusal> */
    private static function amount(BankLine $line, RecordAs $kind, int $recorded): array
    {
        return $recorded === $line->amount_minor ? [] : [self::otherAmount($line, lcfirst($kind->name()).' comes to '.Money::ofMinor($recorded)->formatUnsigned())];
    }

    /**
     * The rule that suggested it is there, in use or removed since, and what it suggested for this line was never undone.
     *
     * @param  bool  $locked  whether the ledger is held, and what decides is to be read with shared locks
     * @return list<Refusal>
     */
    private function rule(BankLine $line, ?int $rule, bool $locked): array
    {
        return match (true) {
            $rule === null => [],
            BankRule::query()->whereKey($rule)->when($locked, static fn ($query) => $query->sharedLock())->first(['id']) === null => [Refusal::of(Reasons::UNKNOWN_BANK_RULE)],
            in_array($rule, $this->reading->rulesTakenOff([$line->id], $locked)[$line->id] ?? [], true) => [Refusal::of(Reasons::BANK_RULE_UNDONE)],
            default => [],
        };
    }

    /**
     * Never after the bank's date, except on the first open date when the
     * bank's is in closed books. Under the ledger's lock the lock date stays.
     *
     * @return list<Refusal>
     */
    private function date(BankLine $line, string $recorded): array
    {
        $bank = Dates::plain($line->line_date);

        if ($recorded <= $bank) {
            return [];
        }

        if ($this->lock->isOpen($bank)) {
            return [Refusal::of(Reasons::RECORDED_AFTER_THE_BANK, sprintf('The bank\'s line is of %s. Give that date or an earlier one.', Dates::words($bank)))];
        }

        $first = (string) $this->lock->firstOpenDate();

        return $recorded === $first ? [] : [Refusal::of(Reasons::RECORDED_AFTER_THE_BANK, sprintf('The bank\'s line is of %s, which is in closed books. Give the first open date, %s.', Dates::words($bank), Dates::words($first)))];
    }
}
