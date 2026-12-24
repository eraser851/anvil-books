<?php

namespace App\Banking;

use App\Expenses\Expenses;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use App\Models\Transfer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Recording from a bank line what the books do not have yet (the bank import
 * plan's section E, "Record as"): an expense, a vendor's refund, a transfer, a
 * sales tax payment, a customer's payment, a refund to a customer or a deposit
 * (RecordAs), and in the same step the match that says the two are one.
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
 *  2. With the ledger held by it: the match this form already made, if any,
 *     is the answer.
 *  3. The amount and the date of what was recorded, against the line.
 *  4. The match, by the rules every match keeps: the line counts, is in no
 *     standing match, and is as the form saw it.
 *
 * A refusal at any step rolls all of it back: no document without its match,
 * and no number used. (A receipt's file may stay in the store with no row, as
 * App\Expenses\Receipts says; it is harmless.)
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
 * Order step 11's rules will record through here too, and add the rule that
 * suggested it to the match (bank_matches.rule_id, which nothing writes yet).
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
        private readonly BankMatches $matches,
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
     *
     * @throws Refused nothing was written
     */
    public function record(BankLine|int $line, RecordAs $kind, array $fields, int $attempt): BankMatch
    {
        $line = $line instanceof BankLine ? $line : BankLine::query()->findOrFail($line);
        $fields = self::withTheBanks($line, $kind, $fields);
        $key = self::requestKey($line->id, $kind->value, $attempt);

        try {
            return DB::transaction(function () use ($line, $kind, $fields, $attempt, $key): BankMatch {
                $document = $this->write($kind, $fields, $key);
                $existing = $this->matches->byRequestKey($key, true);

                if ($existing !== null) {
                    return $existing;
                }

                if (! $document->wasRecentlyCreated) {
                    throw new LogicException("{$kind->name()} has the request key of bank line {$line->id}, but no match has it.");
                }

                $money = LedgerLine::query()->where('entry_id', $document->entry_id)->where('account_id', $line->account_id)->orderBy('line_no')->firstOrFail();
                $refusals = [...self::amount($line, $kind, $money), ...$this->date($line, $money)];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->matches->ofWhatWasMade($line, $attempt, $money, $key, ['made' => 'recorded', 'document_type' => self::documentType($document), 'document_id' => $document->id]);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->matches->byRequestKey($key) ?? throw $collision;
        }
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
     * the amount and the account may be changed.
     *
     * @return array<string, mixed>
     */
    public function startingForm(BankLine $line, RecordAs $kind): array
    {
        $form = self::withTheBanks($line, $kind, [$kind->dateField() => $this->startingDate($line), 'memo' => $line->description]);

        if ($kind === RecordAs::Transfer) {
            return $form + ['reference' => $line->check_number];
        }

        $card = LedgerAccount::query()->whereKey($line->account_id)->value('subtype') === 'credit_card';

        return $kind === RecordAs::Deposit ? $form : $form + [
            'method' => $line->check_number !== null ? 'check' : ($card ? 'card' : 'other'),
            'reference' => $line->check_number,
        ];
    }

    /** What a void calls the document, which is how the match names it. */
    private static function documentType(Expense|Transfer|CustomerPayment|CustomerRefund|Deposit $document): string
    {
        return match (true) {
            $document instanceof CustomerPayment => DocumentVoids::CUSTOMER_PAYMENT,
            $document instanceof CustomerRefund => DocumentVoids::CUSTOMER_REFUND,
            default => $document::DOCUMENT_TYPE,
        };
    }

    /** @param array<string, mixed> $fields */
    private function write(RecordAs $kind, array $fields, string $key): Expense|Transfer|CustomerPayment|CustomerRefund|Deposit
    {
        return match ($kind) {
            RecordAs::Expense => $this->expenses->record($fields, $key),
            RecordAs::VendorRefund => $this->vendorRefunds->record($fields, $key),
            RecordAs::Transfer => $this->transfers->record($fields, $key),
            RecordAs::SalesTaxPayment => $this->taxPayments->record($fields, $key),
            RecordAs::CustomerPayment => $this->payments->record($fields, $key),
            // It takes its customer beside the form; 0 is no contact, which it refuses in its own words.
            RecordAs::CustomerRefund => $this->refunds->pay(SettlementForms::integer($fields['contact_id'] ?? null) ?? 0, $fields, $key),
            RecordAs::Deposit => $this->deposits->record($fields, $key),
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

    /** A deposit and a sales tax payment work out their own total, so the amount is judged by what was posted. @return list<Refusal> */
    private static function amount(BankLine $line, RecordAs $kind, LedgerLine $money): array
    {
        return $money->amount_minor === $line->amount_minor ? [] : [self::otherAmount($line, lcfirst($kind->name())." comes to {$money->amount()->formatUnsigned()}")];
    }

    /**
     * Never after the bank's date, except on the first open date when the
     * bank's is in closed books. The ledger is held, so the lock date stays.
     *
     * @return list<Refusal>
     */
    private function date(BankLine $line, LedgerLine $money): array
    {
        $bank = Dates::plain($line->line_date);
        $recorded = Dates::plain($money->entry_date);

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
