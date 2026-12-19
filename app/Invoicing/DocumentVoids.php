<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceLine;
use App\Models\LedgerEntry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Voiding an issued invoice or credit note (the invoicing plan's sections C,
 * D, G and I), and "Void and copy to a new draft".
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
 * (credit_below_zero: its credit was refunded or applied elsewhere).
 *
 * Once only. The form's request key and the document are each a unique key
 * of voids, and the document's row is locked first: the same form sent again
 * returns the first void, and so does a second void of the same document
 * with the same date and reason (a retried request with a fresh key), as
 * issuing twice returns the first invoice. A different void of a document
 * already void is refused (already_void), carrying the first void's
 * reversal. Each method joins the caller's transaction when one is open.
 */
final class DocumentVoids
{
    public const REASON_LIMIT = 500;

    public const INVOICE = 'invoice';

    public const CREDIT_NOTE = 'credit_note';

    public const RELEASED_INVOICE_VOIDED = 'invoice voided';

    public const RELEASED_CREDIT_NOTE_VOIDED = 'credit note voided';

    public function __construct(
        private readonly Reversal $reversal,
        private readonly Lock $lock,
        private readonly Settlements $settlements,
        private readonly InvoiceDrafts $drafts,
    ) {}

    /**
     * Void an issued invoice, or return the void this request (or the same
     * void asked for again) already made.
     *
     * @throws Refused nothing was written
     */
    public function voidInvoice(Invoice|int $invoice, string $date, string $reason, string $requestKey): DocumentVoid
    {
        [$date, $reason] = $this->checked($date, $reason, $requestKey);
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : $invoice;

        try {
            return DB::transaction(function () use ($invoiceId, $date, $reason, $requestKey): DocumentVoid {
                $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
                $first = $this->repeatOf(self::INVOICE, $invoice->id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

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
     * new key, returns the same void and the same draft.
     *
     * @throws Refused nothing was written
     */
    public function voidAndCopy(Invoice|int $invoice, string $date, string $reason, string $requestKey): VoidedAndCopied
    {
        RequestKeys::require($requestKey);

        return DB::transaction(function () use ($invoice, $date, $reason, $requestKey): VoidedAndCopied {
            $void = $this->voidInvoice($invoice, $date, $reason, $requestKey);
            $invoice = Invoice::query()->findOrFail($void->document_id);

            $draft = $this->drafts->create([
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
            ], RequestKeys::asFormKey($void->request_key));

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

        try {
            return DB::transaction(function () use ($creditNoteId, $date, $reason, $requestKey): DocumentVoid {
                // Its invoice's row first, as issuing a credit note and voiding an invoice lock it.
                $invoiceId = CreditNote::query()->whereKey($creditNoteId)->value('invoice_id');

                if ($invoiceId !== null) {
                    Invoice::query()->whereKey($invoiceId)->lockForUpdate()->first();
                }

                $note = CreditNote::query()->whereKey($creditNoteId)->lockForUpdate()->firstOrFail();
                $first = $this->repeatOf(self::CREDIT_NOTE, $note->id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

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

        $reversal = LedgerEntry::query()->find($first->reversal_entry_id);

        throw Refused::because(Reasons::ALREADY_VOID, sprintf('It was voided already, on %s by %s; a document is voided once.', Dates::words(Dates::plain((string) $first->void_date)), $reversal?->number), $reversal);
    }

    /**
     * The rules every void shares.
     *
     * @return list<Refusal>
     */
    private function common(string $documentType, int $documentId, string $number, bool $carriedIn, string $documentDate, string $date, string $reason, ?string $lastApplication): array
    {
        $refusals = [];

        if ($carriedIn) {
            $refusals[] = Refusal::of(Reasons::CARRIED_IN_ITEM, "{$number} was carried in: it has no entry in Anvil, so there is nothing to void.");
        }

        if ($reason === '') {
            $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Give the reason for the void.');
        } elseif (mb_strlen($reason) > self::REASON_LIMIT) {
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

        return $refusals;
    }

    /**
     * The reversal, the void's row, the releases and one history line.
     *
     * @param  \Closure(): list<InvoiceApplication>  $release
     */
    private function write(string $documentType, int $documentId, string $number, int $entryId, string $date, string $reason, string $requestKey, string $action, string $subject, \Closure $release): DocumentVoid
    {
        $batch = History::batch();
        $reversal = $this->reversal->reverse($entryId, $date, mb_substr("Void of {$number}: {$reason}", 0, 500), $batch);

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
}
