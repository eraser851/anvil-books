<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\VoidChecks;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerEntry;
use App\Models\RefundDraw;
use App\Models\WriteOff;
use App\Recurring\Answers;
use App\Recurring\CopyAnswers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Voiding an issued invoice, credit note, customer payment or refund, and
 * undoing a write-off (the invoicing plan's sections C, D, G and I), and
 * "Void and copy to a new draft".
 *
 * A void is dated by the person (on or after the document's date, after the
 * lock date) and has a reason. It posts the framework's Reversal of the
 * document's entry, unchanged (source "ledger_entry", the entry's id,
 * "reversed"; memo "Void of INV-1048: the reason"), so a document dated in
 * closed books is voided by a reversal dated in open books. It writes one row
 * of voids and one history line, and releases everything applied to or from
 * the document (Settlements): each application gets a release, dated the
 * void's date, so what paid a void invoice becomes the customer's credit
 * again, and a void credit note's credit comes off the invoices it paid.
 *
 * Refused, with every reason at once and nothing written: no reason or one
 * too long; a date in closed books; a date before the document
 * (void_before_document_date) or before anything applied to or from it,
 * which the release would turn around (void_before_application); a
 * carried-in item, which has no entry (carried_in_item). An invoice also
 * while a credit note that is not void names it (credit_note_names_invoice)
 * or a write-off of it stands (write_off_stands). A credit note also while a
 * write-off of its invoice stands, and when the void would leave the
 * customer's credit below zero on its date or any later date
 * (credit_below_zero: its credit was refunded or applied elsewhere). A
 * payment also while a write-off stands on an invoice it paid
 * (write_off_stands), and when taking its credit back would leave the
 * customer's credit below zero on its date or any later date
 * (credit_below_zero: void the refund that drew on it first); what it paid
 * is released on the void's date and owed again. A refund's void releases
 * nothing: from its date the credit it drew from is the customer's again.
 * Undoing a write-off releases its application on the undo's date, so the
 * invoice is owed again (write-off undone). Then whatever App\Ledger\VoidChecks
 * adds: a payment in a deposit that stands is not voided before the deposit is
 * (App\Banking\PaymentsInDeposits).
 *
 * The locks, always in the order every invoicing writer keeps: the
 * customer's contact row (read from the document before the transaction:
 * the column never changes), then the invoices in id order (the invoice
 * voided, a credit note's invoice, the invoices a payment paid, a write-off's
 * invoice), then the
 * document's own row, then the ledger's writer lock; only then are the
 * request key and the document's void read. A credit note's or a payment's
 * void lowers the customer's credit, so it must not cross a refund or an
 * application of the same credit, which hold the customer's row too.
 *
 * Once only. The form's request key and the document are each a unique key
 * of voids: the same form sent again returns the first void, and so does a
 * second void of the same document with the same date and reason (a retried
 * request with a fresh key), as issuing twice returns the first invoice. A
 * different void of a document already void is refused (already_void),
 * carrying the first void's reversal. Each method joins the caller's
 * transaction when one is open; a caller that opens one reads nothing before
 * calling, so what is read after the locks is the newest.
 */
final class DocumentVoids
{
    public const REASON_LIMIT = 500;

    public const INVOICE = 'invoice';

    public const CREDIT_NOTE = 'credit_note';

    public const RELEASED_INVOICE_VOIDED = 'invoice voided';

    public const RELEASED_CREDIT_NOTE_VOIDED = 'credit note voided';

    public const CUSTOMER_PAYMENT = 'customer_payment';

    public const CUSTOMER_REFUND = 'customer_refund';

    public const RELEASED_PAYMENT_VOIDED = 'payment voided';

    public const WRITE_OFF = 'write_off';

    public const RELEASED_WRITE_OFF_UNDONE = 'write-off undone';

    /**
     * The entries this service is reversing at this moment, each only while its document's void is being
     * written (write(), after every rule above held and under the locks): the ledger lets an entry a document
     * posted be reversed only then (App\Ledger\Checks\EntriesCorrectedFromTheirDocument, through
     * InvoicingSources). Nothing outside this class can add to it.
     *
     * @var array<int, true>
     */
    private static array $voiding = [];

    public function __construct(
        private readonly Reversal $reversal,
        private readonly Lock $lock,
        private readonly Settlements $settlements,
        private readonly InvoiceDrafts $drafts,
        private readonly Numbering $numbering,
        private readonly VoidChecks $checks,
        private readonly CopyAnswers $copies,
        private readonly Answers $answers,
    ) {}

    /**
     * Void an issued invoice, or return the void this request (or the same
     * void asked for again) already made.
     *
     * @throws Refused nothing was written
     */
    public function voidInvoice(Invoice|int $invoice, string $date, string $reason, string $requestKey): DocumentVoid
    {
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : $invoice;

        return $this->voidInvoiceOf($invoiceId, Invoice::query()->whereKey($invoiceId)->value('contact_id'), $date, $reason, $requestKey);
    }

    /** voidInvoice(), the customer's id read already, before any transaction. */
    private function voidInvoiceOf(int $invoiceId, mixed $contactId, string $date, string $reason, string $requestKey): DocumentVoid
    {
        [$date, $reason] = $this->checked($date, $reason, $requestKey);

        try {
            return DB::transaction(function () use ($invoiceId, $contactId, $date, $reason, $requestKey): DocumentVoid {
                self::lockCustomer($contactId);
                $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $first = $this->repeatOf(self::INVOICE, $invoice->id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $refusals = $this->invoiceRefusals($invoice, $date, $reason);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write(self::INVOICE, $invoice->id, $invoice->number, (int) $invoice->entry_id, $date, $reason, $requestKey, Action::INVOICE_VOIDED, Action::SUBJECT_INVOICE,
                    fn (): array => $this->settlements->releaseAllTo($invoice->id, $date, self::RELEASED_INVOICE_VOIDED, $requestKey));
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same void at the same moment: the other request's is the answer. Nothing of this one was written.
            return $this->repeatOf(self::INVOICE, $invoiceId, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * "Void and copy to a new draft": the void, then a draft with the void
     * invoice's customer, lines, note and memo, copied from it, in one
     * transaction. The draft takes a number only when it is issued; the void
     * invoice keeps its own. The draft's form key is the void's request key,
     * so the same form sent again, or the same void asked for again with a
     * new key, returns the same void and the same draft, issued since or not.
     *
     * The draft is made only by the request that voids the invoice (R284). When
     * the invoice was void before it and that void has no draft (it was a plain
     * void, or its draft was discarded since), nothing is made and it is refused
     * (already_void): what the invoice charged may be on another draft by then.
     *
     * When the invoice was issued from a schedule's draft, the new draft answers
     * the schedule's date from then on (App\Recurring\CopyAnswers), and the
     * schedule's row is locked before the customer's.
     *
     * @throws Refused nothing was written
     */
    public function voidAndCopy(Invoice|int $invoice, string $date, string $reason, string $requestKey): VoidedAndCopied
    {
        RequestKeys::require($requestKey);
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : $invoice;
        $contactId = Invoice::query()->whereKey($invoiceId)->value('contact_id');
        $issued = InvoiceDraft::query()->where('issued_invoice_id', $invoiceId)->first();
        $answered = $issued === null ? null : $this->answers->naming($issued);

        return DB::transaction(function () use ($invoiceId, $contactId, $date, $reason, $requestKey, $answered): VoidedAndCopied {
            $schedule = $this->copies->hold($answered);
            $void = $this->voidInvoiceOf($invoiceId, $contactId, $date, $reason, $requestKey);
            $invoice = Invoice::query()->findOrFail($void->document_id);
            $formKey = RequestKeys::asFormKey($void->request_key);

            // Asked for again: the draft made the first time. Read plainly, since issuing or saving that draft holds
            // its row while it waits for the customer's, which this request has (create() would ask for the row).
            $draft = InvoiceDraft::query()->where('form_key', $formKey)->first();

            if ($draft === null && ! $void->wasRecentlyCreated) {
                throw self::alreadyVoidWithNoCopy($void, $invoice);
            }

            $draft ??= $this->drafts->create([
                'contact_id' => $invoice->contact_id,
                'note' => $invoice->note,
                'memo' => $invoice->memo,
                'copied_from_invoice_id' => $invoice->id,
                'lines' => InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('line_no')->get()->map(static fn (InvoiceLine $line): array => [
                    'item_id' => $line->item_id,
                    'description' => $line->description,
                    'quantity' => $line->quantity,
                    'unit_price_minor' => $line->unit_price_minor,
                    'account_id' => $line->account_id,
                    'taxable' => (bool) $line->taxable,
                ])->all(),
            ], $formKey);

            if ($draft->wasRecentlyCreated) {
                $this->copies->answer($answered, $schedule, $draft->id);
            }

            return new VoidedAndCopied($void, $draft);
        });
    }

    /**
     * Void an issued credit note, or return the void this request (or the
     * same void asked for again) already made.
     *
     * @throws Refused nothing was written
     */
    public function voidCreditNote(CreditNote|int $creditNote, string $date, string $reason, string $requestKey): DocumentVoid
    {
        [$date, $reason] = $this->checked($date, $reason, $requestKey);
        $creditNoteId = $creditNote instanceof CreditNote ? $creditNote->id : $creditNote;
        $named = CreditNote::query()->whereKey($creditNoteId)->first(['contact_id', 'invoice_id']);

        try {
            return DB::transaction(function () use ($creditNoteId, $named, $date, $reason, $requestKey): DocumentVoid {
                // The customer's row, then its invoice's, as issuing a credit note and voiding an invoice lock them.
                self::lockCustomer($named?->contact_id);

                if ($named?->invoice_id !== null) {
                    Invoice::query()->whereKey($named->invoice_id)->lockForUpdate()->first();
                }

                $note = CreditNote::query()->whereKey($creditNoteId)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $first = $this->repeatOf(self::CREDIT_NOTE, $note->id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $refusals = $this->creditNoteRefusals($note, $date, $reason);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write(self::CREDIT_NOTE, $note->id, $note->number, (int) $note->entry_id, $date, $reason, $requestKey, Action::CREDIT_NOTE_VOIDED, Action::SUBJECT_CREDIT_NOTE,
                    fn (): array => $this->settlements->releaseAllFrom(InvoiceApplication::FROM_CREDIT_NOTE, $note->id, $date, self::RELEASED_CREDIT_NOTE_VOIDED, $requestKey));
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->repeatOf(self::CREDIT_NOTE, $creditNoteId, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * Void a customer payment, or return the void this request (or the same
     * void asked for again) already made. What it paid is released on the
     * void's date.
     *
     * @throws Refused nothing was written
     */
    public function voidPayment(CustomerPayment|int $payment, string $date, string $reason, string $requestKey): DocumentVoid
    {
        [$date, $reason] = $this->checked($date, $reason, $requestKey);
        $paymentId = $payment instanceof CustomerPayment ? $payment->id : $payment;
        // The row never changes, so one that was given is not read again: a caller's transaction would begin with a plain read,
        // and on MySQL then miss what was applied from the payment while the void waited for the customer's row.
        $contactId = $payment instanceof CustomerPayment ? $payment->contact_id : CustomerPayment::query()->whereKey($paymentId)->value('contact_id');

        try {
            return DB::transaction(function () use ($paymentId, $contactId, $date, $reason, $requestKey): DocumentVoid {
                self::lockCustomer($contactId);
                // The invoices it paid, read after the customer's row (which every application from it holds), in id order.
                $invoiceIds = InvoiceApplication::query()->where('from_type', InvoiceApplication::FROM_PAYMENT)->where('from_id', $paymentId)->distinct()->orderBy('invoice_id')->pluck('invoice_id')->map(static fn (mixed $id): int => (int) $id)->all();

                if ($invoiceIds !== []) {
                    Invoice::query()->whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get();
                }

                $payment = CustomerPayment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $first = $this->repeatOf(self::CUSTOMER_PAYMENT, $payment->id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $label = "Payment {$payment->id}";
                $customer = (string) Contact::query()->whereKey($payment->contact_id)->value('name');
                $refusals = $this->paymentRefusals($payment, $invoiceIds, $date, $reason);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write(self::CUSTOMER_PAYMENT, $payment->id, $label, (int) $payment->entry_id, $date, $reason, $requestKey, Action::PAYMENT_VOIDED, Action::SUBJECT_CUSTOMER_PAYMENT,
                    fn (): array => $this->settlements->releaseAllFrom(InvoiceApplication::FROM_PAYMENT, $payment->id, $date, self::RELEASED_PAYMENT_VOIDED, $requestKey),
                    "payment {$payment->id} from {$customer}");
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->repeatOf(self::CUSTOMER_PAYMENT, $paymentId, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * Void a refund, or return the void this request (or the same void asked
     * for again) already made. From the void's date the credit it drew from is
     * the customer's again; nothing is released.
     *
     * @throws Refused nothing was written
     */
    public function voidRefund(CustomerRefund|int $refund, string $date, string $reason, string $requestKey): DocumentVoid
    {
        [$date, $reason] = $this->checked($date, $reason, $requestKey);
        $refundId = $refund instanceof CustomerRefund ? $refund->id : $refund;
        $contactId = CustomerRefund::query()->whereKey($refundId)->value('contact_id');

        try {
            return DB::transaction(function () use ($refundId, $contactId, $date, $reason, $requestKey): DocumentVoid {
                self::lockCustomer($contactId);
                $refund = CustomerRefund::query()->whereKey($refundId)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $first = $this->repeatOf(self::CUSTOMER_REFUND, $refund->id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $label = "Refund {$refund->id}";
                $refusals = $this->refundRefusals($refund, $date, $reason);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                $customer = (string) Contact::query()->whereKey($refund->contact_id)->value('name');

                return $this->write(self::CUSTOMER_REFUND, $refund->id, $label, (int) $refund->entry_id, $date, $reason, $requestKey, Action::REFUND_VOIDED, Action::SUBJECT_CUSTOMER_REFUND,
                    static fn (): array => [], "refund {$refund->id} to {$customer}");
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->repeatOf(self::CUSTOMER_REFUND, $refundId, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * Undo a write-off: a void of it, or the void this request (or the same
     * undo asked for again) already made. The reversal of its entry puts the
     * amount back on receivables for the customer, and its application to the
     * invoice is released on the undo's date ("write-off undone"), so from
     * that date the invoice is open again and takes payments, credit, a credit
     * note or a void. Nothing else is refused beyond the rules every void
     * keeps: while a write-off stands nothing can be applied to its invoice,
     * so nothing can be dated after it that the release would cross.
     *
     * @throws Refused nothing was written
     */
    public function voidWriteOff(WriteOff|int $writeOff, string $date, string $reason, string $requestKey): DocumentVoid
    {
        [$date, $reason] = $this->checked($date, $reason, $requestKey);
        $writeOffId = $writeOff instanceof WriteOff ? $writeOff->id : $writeOff;
        $invoiceId = WriteOff::query()->whereKey($writeOffId)->value('invoice_id');
        $contactId = $invoiceId === null ? null : Invoice::query()->whereKey($invoiceId)->value('contact_id');

        try {
            return DB::transaction(function () use ($writeOffId, $invoiceId, $contactId, $date, $reason, $requestKey): DocumentVoid {
                // The customer's row, then its invoice's, then the write-off's own, as writing it off locked them.
                self::lockCustomer($contactId);

                if ($invoiceId !== null) {
                    Invoice::query()->whereKey($invoiceId)->lockForUpdate()->first();
                }

                $writeOff = WriteOff::query()->whereKey($writeOffId)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $first = $this->repeatOf(self::WRITE_OFF, $writeOff->id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $number = (string) Invoice::query()->whereKey($writeOff->invoice_id)->value('number');
                $label = "the write-off of {$number}";
                $refusals = $this->writeOffRefusals($writeOff, $date, $reason);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write(self::WRITE_OFF, $writeOff->id, $number, (int) $writeOff->entry_id, $date, $reason, $requestKey, Action::WRITE_OFF_UNDONE, Action::SUBJECT_WRITE_OFF,
                    fn (): array => $this->settlements->releaseAllFrom(InvoiceApplication::FROM_WRITE_OFF, $writeOff->id, $date, self::RELEASED_WRITE_OFF_UNDONE, $requestKey),
                    $label);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->repeatOf(self::WRITE_OFF, $writeOffId, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /** Whether this service is writing the void that reverses the entry right now (see $voiding). */
    public static function isVoiding(int $entryId): bool
    {
        return isset(self::$voiding[$entryId]);
    }

    /** The void a form made, if any (a locking read). */
    public function byRequestKey(string $requestKey): ?DocumentVoid
    {
        return DocumentVoid::query()->where('request_key', $requestKey)->sharedLock()->first();
    }

    /**
     * The void that answers this request when one exists: the one the same
     * form made, or the document's void when it has the same date and reason.
     * A different void of a document already void is refused.
     *
     * @throws Refused already_void
     */
    private function repeatOf(string $documentType, int $documentId, string $date, string $reason, string $requestKey): ?DocumentVoid
    {
        $byKey = $this->byRequestKey($requestKey);

        if ($byKey !== null) {
            if ($byKey->document_type !== $documentType || $byKey->document_id !== $documentId) {
                throw new InvalidArgumentException('That request key was used for the void of another document.');
            }

            return $byKey;
        }

        $first = DocumentVoid::query()->where('document_type', $documentType)->where('document_id', $documentId)->sharedLock()->first();

        if ($first === null) {
            return null;
        }

        if (Dates::plain((string) $first->void_date) === $date && $first->reason === $reason) {
            return $first;
        }

        throw self::alreadyVoid($first);
    }

    /** The refusal of a second, different void of a document already void, carrying the first void's reversal. */
    private static function alreadyVoid(DocumentVoid $first): Refused
    {
        $reversal = LedgerEntry::query()->find($first->reversal_entry_id);

        return Refused::because(Reasons::ALREADY_VOID, sprintf('It was voided already, on %s by %s; a document is voided once.', Dates::words(Dates::plain((string) $first->void_date)), $reversal?->number), $reversal);
    }

    /** The refusal of a copy asked for once the invoice is void and no draft of that void is there. */
    private static function alreadyVoidWithNoCopy(DocumentVoid $first, Invoice $invoice): Refused
    {
        $reversal = LedgerEntry::query()->find($first->reversal_entry_id);

        return Refused::because(Reasons::ALREADY_VOID, sprintf('%s was voided already, on %s by %s, so no copy of it was made. Make a new invoice instead, or, if it came from an estimate, copy the estimate\'s lines again.', $invoice->number, Dates::words(Dates::plain((string) $first->void_date)), $reversal?->number), $reversal);
    }

    /**
     * Why a void of a document dated $date would be refused now, as the void
     * itself would say it, without the reason the form asks for, and without
     * writing or locking anything: for a page to say why Void (or Undo) is
     * not offered. An empty list when the void would go through. A document
     * already void gives already_void alone.
     *
     * @param  string  $documentType  one of the five this service voids
     * @return list<Refusal>
     */
    public function refusals(string $documentType, int $documentId, string $date): array
    {
        Dates::require($date);
        $first = $this->settlements->voidOf($documentType, $documentId);

        if ($first !== null) {
            return self::alreadyVoid($first)->refusals();
        }

        return match ($documentType) {
            self::INVOICE => $this->invoiceRefusals(Invoice::query()->findOrFail($documentId), $date, null),
            self::CREDIT_NOTE => $this->creditNoteRefusals(CreditNote::query()->findOrFail($documentId), $date, null),
            self::CUSTOMER_PAYMENT => $this->paymentRefusals(
                CustomerPayment::query()->findOrFail($documentId),
                InvoiceApplication::query()->where('from_type', InvoiceApplication::FROM_PAYMENT)->where('from_id', $documentId)->distinct()->orderBy('invoice_id')->pluck('invoice_id')->map(static fn (mixed $id): int => (int) $id)->all(),
                $date,
                null,
            ),
            self::CUSTOMER_REFUND => $this->refundRefusals(CustomerRefund::query()->findOrFail($documentId), $date, null),
            self::WRITE_OFF => $this->writeOffRefusals(WriteOff::query()->findOrFail($documentId), $date, null),
            default => throw new InvalidArgumentException("There is no void of a {$documentType}."),
        };
    }

    /**
     * An invoice's void: the rules every void keeps, a credit note that names
     * it, a write-off that stands. A null reason is not checked.
     *
     * @return list<Refusal>
     */
    private function invoiceRefusals(Invoice $invoice, string $date, ?string $reason): array
    {
        $refusals = $this->common(self::INVOICE, $invoice->id, $invoice->number, $invoice->kind !== Invoice::KIND_INVOICE, Dates::plain((string) $invoice->issue_date), $date, $reason, $this->settlements->lastApplicationTo($invoice->id));

        foreach ($this->settlements->creditNotesOn($invoice->id) as $note) {
            $refusals[] = Refusal::of(Reasons::CREDIT_NOTE_NAMES_INVOICE, "Credit note {$note->number} names {$invoice->number}. Void the credit note first, then void the invoice.");
        }

        $writeOff = $this->settlements->standingWriteOff($invoice->id);

        if ($writeOff !== null) {
            $refusals[] = Refusal::of(Reasons::WRITE_OFF_STANDS, sprintf(
                'A write-off of %s stands (%s, %s). Undo the write-off first, then void the invoice.',
                $invoice->number,
                Dates::words(Dates::plain((string) $writeOff->write_off_date)),
                LedgerEntry::query()->whereKey($writeOff->entry_id)->value('number'),
            ));
        }

        return $refusals;
    }

    /**
     * A credit note's void: the rules every void keeps, a write-off of its
     * invoice that stands, and the customer's credit below zero.
     *
     * @return list<Refusal>
     */
    private function creditNoteRefusals(CreditNote $note, string $date, ?string $reason): array
    {
        $carriedIn = $note->kind !== CreditNote::KIND_CREDIT_NOTE;
        $noteDate = Dates::plain((string) $note->credit_date);
        $refusals = $this->common(self::CREDIT_NOTE, $note->id, $note->number, $carriedIn, $noteDate, $date, $reason, $this->settlements->lastApplicationFrom(InvoiceApplication::FROM_CREDIT_NOTE, $note->id));

        if (! $carriedIn && $note->invoice_id !== null) {
            $writeOff = $this->settlements->standingWriteOff($note->invoice_id);

            if ($writeOff !== null) {
                $refusals[] = Refusal::of(Reasons::WRITE_OFF_STANDS, sprintf(
                    'A write-off of %s stands (%s). Undo the write-off first, then void the credit note.',
                    Invoice::query()->whereKey($note->invoice_id)->value('number'),
                    Dates::words(Dates::plain((string) $writeOff->write_off_date)),
                ));
            }
        }

        // From the void's date the credit note's credit is gone: what it had not applied comes off the customer's credit.
        $lowest = $this->settlements->lowestCreditFrom($note->contact_id, max($date, $noteDate), fn (string $on): int => $this->settlements->appliedFrom(InvoiceApplication::FROM_CREDIT_NOTE, $note->id, $on) - $note->total_minor);

        if ($lowest < 0) {
            $refusals[] = Refusal::of(Reasons::CREDIT_BELOW_ZERO, sprintf(
                'Voiding it would leave %s\'s credit at %s: the credit it gave was refunded or applied elsewhere. Void that first.',
                Contact::query()->whereKey($note->contact_id)->value('name'),
                Money::ofMinor($lowest)->format(),
            ));
        }

        return $refusals;
    }

    /**
     * A payment's void: the rules every void keeps, a write-off that stands
     * on an invoice it paid, and the customer's credit below zero.
     *
     * @param  list<int>  $invoiceIds  the invoices it paid, in id order
     * @return list<Refusal>
     */
    private function paymentRefusals(CustomerPayment $payment, array $invoiceIds, string $date, ?string $reason): array
    {
        $paymentDate = Dates::plain((string) $payment->payment_date);
        $label = "Payment {$payment->id}";
        $refusals = $this->common(self::CUSTOMER_PAYMENT, $payment->id, $label, false, $paymentDate, $date, $reason, $this->settlements->lastApplicationFrom(InvoiceApplication::FROM_PAYMENT, $payment->id));

        foreach ($invoiceIds as $invoiceId) {
            $writeOff = $this->settlements->standingWriteOff($invoiceId);

            if ($writeOff !== null) {
                $refusals[] = Refusal::of(Reasons::WRITE_OFF_STANDS, sprintf(
                    'A write-off of %s stands (%s), and %s paid it. Undo the write-off first, then void the payment.',
                    Invoice::query()->whereKey($invoiceId)->value('number'),
                    Dates::words(Dates::plain((string) $writeOff->write_off_date)),
                    $label,
                ));
            }
        }

        // From the void's date the payment's credit is gone: what it had not applied comes off the customer's credit.
        $lowest = $this->settlements->lowestCreditFrom($payment->contact_id, max($date, $paymentDate), fn (string $on): int => $this->settlements->appliedFrom(InvoiceApplication::FROM_PAYMENT, $payment->id, $on) - $payment->amount_minor);

        if ($lowest < 0) {
            $customer = (string) Contact::query()->whereKey($payment->contact_id)->value('name');
            $refusals[] = Refusal::of(Reasons::CREDIT_BELOW_ZERO, sprintf('Voiding it would leave %s\'s credit at %s: %s', $customer, Money::ofMinor($lowest)->format(), $this->whereTheCreditWent($payment)));
        }

        return $refusals;
    }

    /** @return list<Refusal> a refund's void: the rules every void keeps */
    private function refundRefusals(CustomerRefund $refund, string $date, ?string $reason): array
    {
        return $this->common(self::CUSTOMER_REFUND, $refund->id, "Refund {$refund->id}", false, Dates::plain((string) $refund->refund_date), $date, $reason, null);
    }

    /** @return list<Refusal> a write-off's undo: the rules every void keeps */
    private function writeOffRefusals(WriteOff $writeOff, string $date, ?string $reason): array
    {
        $number = (string) Invoice::query()->whereKey($writeOff->invoice_id)->value('number');

        return $this->common(self::WRITE_OFF, $writeOff->id, ucfirst("the write-off of {$number}"), false, Dates::plain((string) $writeOff->write_off_date), $date, $reason, $this->settlements->lastApplicationFrom(InvoiceApplication::FROM_WRITE_OFF, $writeOff->id));
    }

    /**
     * The rules every void shares, and those registered for the document
     * (VoidChecks). A null reason is not checked: it is a page asking whether
     * the void is possible, before the reason is typed and without a lock
     * (refusals()); the voids themselves always give one, under theirs.
     *
     * @return list<Refusal>
     */
    private function common(string $documentType, int $documentId, string $number, bool $carriedIn, string $documentDate, string $date, ?string $reason, ?string $lastApplication): array
    {
        $refusals = [];

        if ($carriedIn) {
            $refusals[] = Refusal::of(Reasons::CARRIED_IN_ITEM, "{$number} was carried in: it has no entry in Anvil Books, so there is nothing to void.");
        }

        if ($reason === '') {
            $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Give the reason for the void.');
        } elseif ($reason !== null && mb_strlen($reason) > self::REASON_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.');
        }

        $through = $this->lock->closedThrough();

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s. A void is dated after it.', Dates::words($through)));
        }

        if ($date < $documentDate) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_DOCUMENT_DATE, sprintf('%s is dated %s. Date the void on or after it.', $number, Dates::words($documentDate)));
        } elseif ($lastApplication !== null && $date < $lastApplication) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_APPLICATION, sprintf('Something applied to or from %s is dated %s. Date the void on or after it.', $number, Dates::words($lastApplication)));
        }

        return [...$refusals, ...$this->checks->run($documentType, $documentId, $date, $reason !== null)];
    }

    /**
     * The reversal, the void's row, the releases and one history line.
     *
     * @param  \Closure(): list<InvoiceApplication>  $release
     */
    private function write(string $documentType, int $documentId, string $number, int $entryId, string $date, string $reason, string $requestKey, string $action, string $subject, \Closure $release, ?string $memoLabel = null): DocumentVoid
    {
        $batch = History::batch();
        $memoLabel ??= $number;
        self::$voiding[$entryId] = true;

        try {
            $reversal = $this->reversal->reverse($entryId, $date, mb_substr("Void of {$memoLabel}: {$reason}", 0, 500), $batch);
        } finally {
            unset(self::$voiding[$entryId]);
        }

        $void = DocumentVoid::query()->create([
            'document_type' => $documentType,
            'document_id' => $documentId,
            'void_date' => $date,
            'reason' => $reason,
            'reversal_entry_id' => $reversal->id,
            'request_key' => $requestKey,
            'voided_at' => Clock::utc(),
            'voided_by' => auth()->id(),
        ]);

        $releases = $release();

        History::record($action, $subject, $documentId, null, [
            'number' => $number,
            'void_id' => $void->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal' => $reversal->number,
            'released' => array_map(static fn (InvoiceApplication $released): array => [
                'application_id' => $released->releases_application_id,
                'invoice_id' => $released->invoice_id,
                'from_type' => $released->from_type,
                'from_id' => $released->from_id,
                'amount_minor' => -$released->amount_minor,
            ], $releases),
        ], $batch);

        return $void;
    }

    /**
     * The date and reason as kept, or a refusal of a date that is not one.
     *
     * @return array{0: string, 1: string}
     *
     * @throws Refused
     */
    private function checked(string $date, string $reason, string $requestKey): array
    {
        RequestKeys::require($requestKey);
        $date = trim($date);

        if (! Dates::isDate($date)) {
            throw Refused::because(Reasons::DATE_INVALID);
        }

        return [$date, trim($reason)];
    }

    /** The customer's row, locked first (see the class). */
    private static function lockCustomer(mixed $contactId): void
    {
        if ($contactId !== null) {
            Contact::query()->whereKey((int) $contactId)->lockForUpdate()->first();
        }
    }

    /** Why a payment's void would leave the credit below zero: the refunds that drew on it, or its credit applied elsewhere. */
    private function whereTheCreditWent(CustomerPayment $payment): string
    {
        $refunds = [];

        foreach (RefundDraw::query()->where('from_type', InvoiceApplication::FROM_PAYMENT)->where('from_id', $payment->id)->orderBy('id')->get() as $draw) {
            $refund = CustomerRefund::query()->findOrFail($draw->refund_id);

            if ($this->settlements->voidOf(self::CUSTOMER_REFUND, $refund->id) === null) {
                $refunds[] = sprintf('%s of it was refunded on %s (refund %d, %s)', Money::ofMinor($draw->amount_minor)->format(), Dates::words(Dates::plain((string) $refund->refund_date)), $refund->id, LedgerEntry::query()->whereKey($refund->entry_id)->value('number'));
            }
        }

        return $refunds === []
            ? 'its credit was refunded or applied elsewhere. Void that first.'
            : implode('; ', $refunds).'. Void the refund first.';
    }
}
