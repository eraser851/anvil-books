<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Invoice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Moving in (the invoicing plan's section J, V16): the open invoices and the
 * customers' credits a business brings from before its invoicing start date,
 * entered by a form so they can be paid, credited and aged like any invoice.
 * They post nothing: the opening entry or earlier journal entries already
 * hold them on receivables, and CarriedInCheck says, customer by customer,
 * whether they match.
 *
 * A carried-in invoice: the customer, its number in the old books (kept as
 * text, up to 24 characters), its issue and due dates, and the amount still
 * owed on it. A row of invoices of kind "carried_in", with no lines, no tax,
 * no entry and no PDF, keeping the copies an issued invoice keeps (the
 * customer's billing name, address, email and exemption, the business's name
 * and address). It takes payments, applied credit and a write-off; not a
 * credit note or a void (carried_in_item).
 *
 * A carried-in credit (approved December 19, 2026): the customer, its date
 * and amount, and an optional note of where it came from. A row of
 * credit_notes of kind "carried_in", numbered from its own sequence, "CI-"
 * and four digits (DocumentNumbers), with no invoice, lines, entry or PDF. It
 * is drawn like any credit, oldest first (Settlements).
 *
 * Both are dated before the invoicing start date, which must be set first
 * (no_invoicing_start_date, carried_in_not_before_start). Entering one fixes
 * the start date (InvoicingSettings). Neither is ever changed or deleted (the
 * tables are insert-only): one entered by mistake is cancelled by its opposite,
 * which posts nothing either (a carried-in credit applied to the invoice, or a
 * carried-in invoice the credit is applied to), both seen in the history. A
 * write-off would take from receivables an amount the ledger never held.
 * Withdrawing one is not offered in 0.7.
 *
 * Each is one transaction, all or nothing, with the locks in the order every
 * invoicing writer keeps: the customer's contact row, then the document
 * table's sequence (the invoice sequence for a carried-in invoice, which every
 * writer of invoices takes first so the ids each chooses under it never meet;
 * the credit note sequence and then the carried-in credit's own for a
 * carried-in credit, for the same reason), then the ledger's writer lock (so
 * a change of the start date never crosses it), and only then the key:
 *  - a carried-in invoice is kept once per old number: entering the same
 *    number again with the same customer, dates and amount (a form sent
 *    twice) returns the first; with anything else it is refused
 *    (old_number_used);
 *  - a carried-in credit carries the form's request key, stored under the
 *    credit notes' unique key, so the same form sent twice gives one credit.
 * One history line each.
 */
final class CarriedIn
{
    public const NUMBER_LIMIT = 24;

    public const NOTE_LIMIT = 500;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly DocumentNumbers $numbers,
        private readonly InvoicingSettings $settings,
        private readonly SettlementForms $forms,
    ) {}

    /**
     * Enter a carried-in invoice, or return the one already entered with the
     * same old number and details. $fields: ['contact_id' => int,
     * 'old_number' => string, 'issue_date' => 'YYYY-MM-DD', 'due_date' =>
     * 'YYYY-MM-DD', 'amount_minor' => int].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function invoice(array $fields): Invoice
    {
        $contactId = SettlementForms::integer($fields['contact_id'] ?? null);
        $number = trim((string) ($fields['old_number'] ?? ''));
        $amount = SettlementForms::integer($fields['amount_minor'] ?? null);
        [$issueDate, $dueDate, $dateRefusals] = self::dates($fields['issue_date'] ?? null, $fields['due_date'] ?? null, true);

        try {
            return DB::transaction(function () use ($contactId, $number, $amount, $issueDate, $dueDate, $dateRefusals): Invoice {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $this->numbering->holdSequence(DocumentNumbers::INVOICE);
                $this->numbering->holdLedger();

                $existing = $number === '' ? null : $this->byOldNumber($number);

                if ($existing !== null && $contact !== null && $existing->contact_id === $contact->id && $existing->total_minor === $amount
                    && Dates::plain((string) $existing->issue_date) === $issueDate && Dates::plain((string) $existing->due_date) === $dueDate) {
                    return $existing;
                }

                $refusals = [...$this->forms->customer($contact), ...$dateRefusals, ...$this->beforeStart($issueDate, 'invoice')];

                if ($number === '') {
                    $refusals[] = Refusal::of(Reasons::OLD_NUMBER_REQUIRED);
                } elseif (mb_strlen($number) > self::NUMBER_LIMIT) {
                    $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The old number is at most '.self::NUMBER_LIMIT.' characters.');
                } elseif ($existing !== null) {
                    $refusals[] = Refusal::of(Reasons::OLD_NUMBER_USED, sprintf(
                        'Invoice %s was carried in already, for %s, %s owed, issued %s. Each old number is carried in once.',
                        $existing->number,
                        $existing->bill_to_name,
                        Money::ofMinor($existing->total_minor)->format(),
                        Dates::words(Dates::plain((string) $existing->issue_date)),
                    ));
                }

                array_push($refusals, ...self::amount($amount, 'still owed'));

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var Contact $contact */
                /** @var int $amount */
                /** @var string $issueDate */
                /** @var string $dueDate */
                return $this->writeInvoice($contact, $number, $issueDate, $dueDate, $amount);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // Entered at the same moment by another request: its invoice is the answer when it is the same one.
            $existing = $this->byOldNumber($number);

            return $existing !== null && $existing->contact_id === $contactId && $existing->total_minor === $amount ? $existing : throw $collision;
        }
    }

    /**
     * Enter a carried-in credit, or return the one this form already entered.
     * $fields: ['contact_id' => int, 'credit_date' => 'YYYY-MM-DD',
     * 'amount_minor' => int, 'note' => ?string (kept as the credit's reason)].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function credit(array $fields, string $requestKey): CreditNote
    {
        RequestKeys::require($requestKey);
        $contactId = SettlementForms::integer($fields['contact_id'] ?? null);
        $amount = SettlementForms::integer($fields['amount_minor'] ?? null);
        $note = SettlementForms::text($fields['note'] ?? null);
        [$date, , $dateRefusals] = self::dates($fields['credit_date'] ?? null, null, false);

        try {
            return DB::transaction(function () use ($contactId, $amount, $note, $date, $dateRefusals, $requestKey): CreditNote {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $this->numbering->holdSequence(DocumentNumbers::CREDIT_NOTE);
                $this->numbering->holdSequence(DocumentNumbers::CARRIED_IN_CREDIT);
                $this->numbering->holdLedger();
                $existing = $this->creditByRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $refusals = [...$this->forms->customer($contact), ...$dateRefusals, ...$this->beforeStart($date, 'credit'), ...self::amount($amount, 'of the credit')];

                if ($note !== null && mb_strlen($note) > self::NOTE_LIMIT) {
                    $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The note is at most '.self::NOTE_LIMIT.' characters.');
                }

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var Contact $contact */
                /** @var int $amount */
                /** @var string $date */
                return $this->writeCredit($contact, $date, $amount, $note ?? '', $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->creditByRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * The carried-in invoice with this old number, if any. A plain read: every
     * writer of invoices takes the invoice sequence and the ledger before it
     * reads anything plainly, as invoice() does, so it sees the newest. The
     * number may be another customer's invoice, whose row a payment of it may
     * hold while it waits for the ledger, so its lock is not asked for.
     */
    public function byOldNumber(string $number): ?Invoice
    {
        return Invoice::query()->where('kind', Invoice::KIND_CARRIED_IN)->where('number', $number)->first();
    }

    /** The carried-in credit a form entered, if any (a locking read). */
    public function creditByRequestKey(string $requestKey): ?CreditNote
    {
        return CreditNote::query()->where('request_key', $requestKey)->where('kind', CreditNote::KIND_CARRIED_IN)->sharedLock()->first();
    }

    private function writeInvoice(Contact $contact, string $number, string $issueDate, string $dueDate, int $amount): Invoice
    {
        $seller = Seller::now();
        $invoice = new Invoice([
            'kind' => Invoice::KIND_CARRIED_IN,
            'number' => $number,
            'contact_id' => $contact->id,
            'issue_date' => $issueDate,
            'due_date' => $dueDate,
            'terms_days' => null,
            ...self::copies($contact, $seller),
            'tax_rate_name' => null,
            'tax_rate_millionths' => null,
            'subtotal_minor' => $amount,
            'taxable_minor' => 0,
            'exempt_minor' => 0,
            'tax_minor' => 0,
            'total_minor' => $amount,
            'note' => null,
            'memo' => null,
            'entry_id' => null,
            'pdf_sha256' => null,
            'issued_at' => Clock::utc(),
            'issued_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole, with an id chosen as every writer of invoices chooses it: the next
        // after the largest, under the invoice sequence's lock and the ledger's, held since the start.
        $invoice->id = DocumentIds::next(Invoice::class);
        $invoice->save();

        History::record(Action::CARRIED_IN_INVOICE_ADDED, Action::SUBJECT_INVOICE, $invoice->id, null, [
            'number' => $number,
            'contact_id' => $contact->id,
            'issue_date' => $issueDate,
            'due_date' => $dueDate,
            'amount_minor' => $amount,
        ]);

        return $invoice;
    }

    private function writeCredit(Contact $contact, string $date, int $amount, string $note, string $requestKey): CreditNote
    {
        $seller = Seller::now();
        $credit = new CreditNote([
            'kind' => CreditNote::KIND_CARRIED_IN,
            'number' => $this->numbers->next(DocumentNumbers::CARRIED_IN_CREDIT),
            'contact_id' => $contact->id,
            'invoice_id' => null,
            'credit_date' => $date,
            'reason' => $note,
            ...self::copies($contact, $seller),
            'tax_rate_name' => null,
            'tax_rate_millionths' => null,
            'subtotal_minor' => $amount,
            'taxable_minor' => 0,
            'exempt_minor' => 0,
            'tax_minor' => 0,
            'total_minor' => $amount,
            'entry_id' => null,
            'pdf_sha256' => null,
            'request_key' => $requestKey,
            'issued_at' => Clock::utc(),
            'issued_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole; the id is chosen under the credit note sequence's lock, as every
        // writer of credit_notes chooses it. The ledger is held too, so the last row itself is not asked for.
        $credit->id = DocumentIds::next(CreditNote::class);
        $credit->save();

        History::record(Action::CARRIED_IN_CREDIT_ADDED, Action::SUBJECT_CREDIT_NOTE, $credit->id, null, [
            'number' => $credit->number,
            'contact_id' => $contact->id,
            'credit_date' => $date,
            'amount_minor' => $amount,
            'note' => $note === '' ? null : $note,
        ]);

        return $credit;
    }

    /**
     * The copies an issued document keeps: the customer's billing details and
     * exemption, and the business's name and address, as they stand now.
     *
     * @param  array{name: string, address: string|null}  $seller
     * @return array<string, mixed>
     */
    private static function copies(Contact $contact, array $seller): array
    {
        $blankToNull = static fn (?string $text): ?string => $text === null || trim($text) === '' ? null : trim($text);

        return [
            'bill_to_name' => mb_substr($contact->name, 0, 200),
            'bill_to_address' => $blankToNull($contact->address),
            'bill_to_email' => $blankToNull($contact->email),
            'seller_name' => $seller['name'],
            'seller_address' => $seller['address'],
            'tax_exempt' => (bool) $contact->tax_exempt,
            'tax_exempt_note' => $contact->tax_exempt ? $contact->tax_exempt_note : null,
        ];
    }

    /**
     * The invoicing start date is set and the item is dated before it.
     *
     * @return list<Refusal>
     */
    private function beforeStart(?string $date, string $what): array
    {
        $start = $this->settings->startDate();

        if ($start === null) {
            return [Refusal::of(Reasons::NO_INVOICING_START_DATE)];
        }

        if ($date !== null && $date >= $start) {
            return [Refusal::of(Reasons::CARRIED_IN_NOT_BEFORE_START, sprintf(
                'Invoicing starts on %s: a carried-in %s is from before it, so date it %s or earlier.',
                Dates::words($start),
                $what,
                Dates::words(Dates::addDays($start, -1)),
            ))];
        }

        return [];
    }

    /**
     * The date, and the due date when $withDue, read from the form, with their
     * refusals (a missing date, one that is not a date, a due date before the
     * issue date).
     *
     * @return array{0: string|null, 1: string|null, 2: list<Refusal>}
     */
    private static function dates(mixed $first, mixed $second, bool $withDue): array
    {
        $refusals = [];
        $read = static function (mixed $value, string $missing) use (&$refusals): ?string {
            $date = $value === null ? '' : trim((string) $value);

            if ($date === '') {
                $refusals[] = Refusal::of(Reasons::DATE_REQUIRED, $missing);

                return null;
            }

            if (! Dates::isDate($date)) {
                $refusals[] = Refusal::of(Reasons::DATE_INVALID);

                return null;
            }

            return $date;
        };

        $one = $read($first, $withDue ? 'Give the issue date.' : 'Give the date.');
        $two = $withDue ? $read($second, 'Give the due date.') : null;

        if ($one !== null && $two !== null && $two < $one) {
            $refusals[] = Refusal::of(Reasons::DUE_BEFORE_ISSUE, sprintf('The due date, %s, is before the issue date, %s.', Dates::words($two), Dates::words($one)));
        }

        return [$one, $two, $refusals];
    }

    /** @return list<Refusal> */
    private static function amount(?int $amount, string $what): array
    {
        if ($amount === null || $amount <= 0) {
            return [Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO, "The amount {$what} must be above \$0.00.")];
        }

        if ($amount > SettlementForms::AMOUNT_LIMIT) {
            return [Refusal::of(Reasons::AMOUNT_TOO_LARGE)];
        }

        return [];
    }
}
