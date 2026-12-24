<?php

namespace App\Invoicing;

use Anvil\Core\Money;
use App\Expenses\ExpenseAccounts;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use Illuminate\Support\Collection;

/**
 * What the payment, apply-credit and refund forms share (the invoicing
 * plan's section D): reading their fields, the refusals of a customer, a
 * date, an amount, a bank-type account, a method and the text fields, and
 * the rules every application to an invoice keeps. Each refusal carries the
 * fixture's name (tests/Support/LarkspurInvoicing, conventions.refusal_reasons)
 * where it has one.
 *
 * The rules for applications to invoices, on the date of the change and on
 * every later date on which anything is already recorded (approved December
 * 19, 2026): the invoice is the customer's, not void, with no write-off
 * standing; the date is on or after the invoice's date; and what is applied
 * to an invoice, added up over the form's rows, is not more than the least
 * open balance the invoice has on that date or any later date. A row of
 * $0.00 applies nothing and is left out (the form lists every open invoice);
 * a row below zero is refused.
 */
final class SettlementForms
{
    public const REFERENCE_LIMIT = 100;

    public const MEMO_LIMIT = 500;

    /** The largest amount a form takes: $999,999,999,999.99, as a document's total. */
    public const AMOUNT_LIMIT = 99_999_999_999_999;

    /** How a method reads in an entry's memo ("Payment from X, bank transfer Transfer 0303"). */
    private const METHOD_WORDS = ['check' => 'check', 'cash' => 'cash', 'card' => 'card', 'bank_transfer' => 'bank transfer', 'other' => 'other'];

    public function __construct(
        private readonly Lock $lock,
        private readonly InvoicingSettings $settings,
        private readonly Settlements $settlements,
    ) {}

    /** A date field: trimmed, today when left out, refused when it is not a date. @throws Refused */
    public static function date(mixed $value, string $today): string
    {
        $date = $value === null ? $today : trim((string) $value);

        if (! Dates::isDate($date)) {
            throw Refused::because(Reasons::DATE_INVALID);
        }

        return $date;
    }

    /** A text field: trimmed, null when empty. */
    public static function text(mixed $value): ?string
    {
        $text = $value === null ? '' : trim((string) $value);

        return $text === '' ? null : $text;
    }

    /** An id or an amount: an int, or null when it is not one. */
    public static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/\A-?\d{1,18}\z/', $value) === 1 ? (int) $value : null;
    }

    /**
     * The form's rows applying amounts to invoices, as [invoice id, amount],
     * in the order given; rows of $0.00 left out.
     *
     * @return list<array{0: int|null, 1: int|null}>
     */
    public static function rows(mixed $rows): array
    {
        $kept = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $row = is_array($row) ? $row : [];
            $amount = self::integer($row['amount_minor'] ?? null);

            if ($amount !== 0) {
                $kept[] = [self::integer($row['invoice_id'] ?? null), $amount];
            }
        }

        return $kept;
    }

    /** ", check 2231", ", cash": the method and reference as an entry's memo names them. */
    public static function methodAndReference(string $method, ?string $reference): string
    {
        return ', '.(self::METHOD_WORDS[$method] ?? $method).($reference === null ? '' : ' '.$reference);
    }

    /**
     * The customer's refusals: none chosen, or one that does not exist or is
     * not a customer. A retired customer still pays, is refunded and has its
     * credit applied: retiring stops new invoices, not settling old ones.
     *
     * @return list<Refusal>
     */
    public function customer(?Contact $contact): array
    {
        if ($contact === null) {
            return [Refusal::of(Reasons::CUSTOMER_REQUIRED)];
        }

        if (! $contact->is_customer) {
            return [Refusal::of(Reasons::NOT_A_CUSTOMER, "{$contact->name} is not marked a customer.")];
        }

        return [];
    }

    /**
     * The lock date, the books' start and the invoicing start date (which
     * must be set: no document is written before it is).
     *
     * @param  string  $what  "a payment", "credit", "a refund", "a write-off"
     * @return list<Refusal>
     */
    public function dates(string $date, string $what): array
    {
        $refusals = [];
        $through = $this->lock->closedThrough();
        $booksStart = $this->lock->booksStart();
        $invoicingStart = $this->settings->startDate();

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s, so %s can\'t be dated %s. Date it after %s.', Dates::words($through), $what, Dates::words($date), Dates::words($through)));
        }

        if ($booksStart !== null && $date < $booksStart) {
            $refusals[] = Refusal::of(Reasons::BEFORE_BOOKS_START, sprintf('The books start on %s. Date it on or after that.', Dates::words($booksStart)));
        }

        if ($invoicingStart === null) {
            $refusals[] = Refusal::of(Reasons::NO_INVOICING_START_DATE);
        } elseif ($date < $invoicingStart) {
            $refusals[] = Refusal::of(Reasons::BEFORE_INVOICING_START, sprintf('Invoicing starts on %s. Date it on or after that.', Dates::words($invoicingStart)));
        }

        return $refusals;
    }

    /**
     * Whether an account is the one a customer's payment may wait in until it is deposited: it has the role
     * undeposited funds, is not retired, and is not itself a bank or card account (money in one of those is there
     * already, with nothing to deposit).
     */
    public static function isUndepositedFunds(?LedgerAccount $account): bool
    {
        return $account !== null && $account->role === 'undeposited_funds' && ! $account->isRetired() && ! in_array($account->subtype, ExpenseAccounts::MONEY_SUBTYPES, true);
    }

    /**
     * The money fields: an amount above zero, a bank-type account in the chart
     * and not retired, a method, and the reference and memo not too long.
     *
     * @param  bool  $mayWait  whether the money may go into undeposited funds instead: a customer's payment may, and nothing else
     * @return list<Refusal>
     */
    public function money(?int $amount, ?int $accountId, string $method, ?string $reference, ?string $memo, bool $mayWait = false): array
    {
        $refusals = [];

        if ($amount === null || $amount <= 0) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO);
        } elseif ($amount > self::AMOUNT_LIMIT) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_TOO_LARGE);
        }

        $account = $accountId === null ? null : LedgerAccount::query()->find($accountId);

        if (($account === null || $account->subtype !== 'bank' || $account->retired_at !== null) && ! ($mayWait && self::isUndepositedFunds($account))) {
            $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_BANK, $mayWait ? 'Choose a bank account or a cash box kept as one, or undeposited funds for money you will pay in later.' : null);
        }

        if (! in_array($method, CustomerPayment::METHODS, true)) {
            $refusals[] = Refusal::of(Reasons::METHOD_INVALID);
        }

        if ($reference !== null && mb_strlen($reference) > self::REFERENCE_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reference is at most '.self::REFERENCE_LIMIT.' characters.');
        }

        if ($memo !== null && mb_strlen($memo) > self::MEMO_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The memo is at most '.self::MEMO_LIMIT.' characters.');
        }

        if (LedgerAccount::query()->where('role', 'receivables')->doesntExist()) {
            $refusals[] = Refusal::of(Reasons::NO_RECEIVABLES_ACCOUNT);
        }

        return $refusals;
    }

    /**
     * The rules every application to an invoice keeps (see the class).
     *
     * @param  list<array{0: int|null, 1: int|null}>  $rows  [invoice id, amount]
     * @param  Collection<int, Invoice>  $invoices  the rows' invoices, locked, by id
     * @return list<Refusal>
     */
    public function applications(int $contactId, string $date, array $rows, Collection $invoices): array
    {
        $refusals = [];
        $wanted = [];

        foreach ($rows as $index => [$invoiceId, $amount]) {
            // The row as the form lists it (the first is 1), so a page can mark it.
            $line = $index + 1;
            $invoice = $invoiceId === null ? null : $invoices->get($invoiceId);

            if ($invoice === null || $invoice->contact_id !== $contactId) {
                $refusals[] = Refusal::of(Reasons::INVOICE_OTHER_CUSTOMER, null, $line);

                continue;
            }

            if ($amount === null || $amount < 0) {
                $refusals[] = Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO, "The amount applied to {$invoice->number} must be above \$0.00.", $line);

                continue;
            }

            $void = $this->settlements->voidOf('invoice', $invoice->id);

            if ($void !== null) {
                $refusals[] = Refusal::of(Reasons::INVOICE_VOID, sprintf('%s was voided on %s, so nothing can be applied to it.', $invoice->number, Dates::words(Dates::plain((string) $void->void_date))), $line);
            }

            $writeOff = $this->settlements->standingWriteOff($invoice->id);

            if ($writeOff !== null) {
                $refusals[] = Refusal::of(Reasons::WRITE_OFF_STANDS, sprintf('A write-off of %s stands (%s). Undo the write-off first.', $invoice->number, Dates::words(Dates::plain((string) $writeOff->write_off_date))), $line);
            }

            $wanted[$invoice->id] = ($wanted[$invoice->id] ?? 0) + $amount;
            $open = $this->settlements->lowestOpenBalanceFrom($invoice, $date);

            if ($void === null && $wanted[$invoice->id] > $open) {
                $refusals[] = Refusal::of(Reasons::APPLICATION_OVER_OPEN_BALANCE, sprintf(
                    '%s\'s open balance is %s on %s or later%s. %s is %s more.',
                    $invoice->number,
                    Money::ofMinor($open)->format(),
                    Dates::words($date),
                    $this->loweredBy($invoice),
                    Money::ofMinor($wanted[$invoice->id])->format(),
                    Money::ofMinor($wanted[$invoice->id] - $open)->format(),
                ), $line);
            }

            $invoiceDate = Dates::plain((string) $invoice->issue_date);

            if ($date < $invoiceDate) {
                $refusals[] = Refusal::of(Reasons::APPLICATION_BEFORE_DOCUMENT_DATE, sprintf('%s is dated %s: nothing can be applied to it before that.', $invoice->number, Dates::words($invoiceDate)), $line);
            }
        }

        return $refusals;
    }

    /**
     * ": credit note CN-0001 lowered it on March 5, 2027": the credit notes that lower the invoice's open
     * balance, named in the over-balance sentence (mockups/books-0.7, BM86); empty when there are none.
     */
    private function loweredBy(Invoice $invoice): string
    {
        $notes = array_map(
            static fn (CreditNote $note): string => sprintf('credit note %s lowered it on %s', $note->number, Dates::words(Dates::plain((string) $note->credit_date))),
            $this->settlements->creditNotesOn($invoice->id),
        );

        return $notes === [] ? '' : ': '.implode(', and ', $notes);
    }

    /**
     * The invoices a form's rows name, locked in id order (the lock order is
     * the customer's row, then these).
     *
     * @param  list<array{0: int|null, 1: int|null}>  $rows
     * @return Collection<int, Invoice>
     */
    public static function lockInvoices(array $rows): Collection
    {
        return self::invoices($rows, true);
    }

    /**
     * The invoices a form's rows name, by id: read plainly for a question, or locked for the record it asks about.
     *
     * @param  list<array{0: int|null, 1: int|null}>  $rows
     * @return Collection<int, Invoice>
     */
    public static function invoices(array $rows, bool $locked = false): Collection
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 0), static fn (?int $id): bool => $id !== null)));
        sort($ids);

        return $ids === [] ? new Collection : Invoice::query()->whereIn('id', $ids)->orderBy('id')->when($locked, static fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
    }
}
