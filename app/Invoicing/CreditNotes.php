<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use Anvil\Platform\Pdf\PdfException;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Issuing a credit note (the invoicing plan's sections D, E, G and H). A
 * credit note is written in one form, with no saved draft, and issued at
 * once: issue() takes the checked form and its request key.
 *
 * It names one issued invoice that is not void and takes from it the
 * customer, the kept tax rate and the exemption. Its lines are an invoice's
 * (DocumentLines). Its figures follow section E, and its tax section D: the
 * taxable amount at the invoice's kept rate, worked once for the credit note,
 * half away from zero, never more than the invoice's tax not yet credited,
 * and exactly that tax when it takes the invoice's whole taxable amount not
 * yet credited (InvoiceArithmetic::creditNoteTax()).
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. A credit note already issued with this request key is returned: the
 *     same form sent twice gives one credit note (the unique request key; a
 *     second request at the same moment waits on it and then reads it).
 *  2. The customer's row and then the invoice's are locked (the order every
 *     invoicing writer keeps), so two credit notes or a credit note and a
 *     void of one invoice never cross; then the credit note sequence's row
 *     and the ledger's, before the request key is read (step 1 happens after
 *     the locks) and before the lock date is: a close, which holds the
 *     ledger, writes the next row after the one that is read.
 *  3. Every refusal is named at once and nothing is written: a carried-in
 *     invoice (carried_in_item), a void invoice (invoice_void), a write-off
 *     standing (write_off_stands); a date in closed books or before the
 *     invoice (credit_note_before_invoice); no reason; the lines' rules; a
 *     total of $0.00 or less; and a total that, with the invoice's other
 *     credit notes not void, is more than the invoice's total on the credit
 *     note's date or on any later date (credit_note_over_invoice).
 *  4. The next "CN-" number is taken, only now.
 *  5. What it applies to its invoice is worked out: its total, up to the
 *     invoice's lowest open balance on its date and every later date; any
 *     rest is the customer's credit.
 *  6. The PDF is made from the rows about to be written; a failed render
 *     refuses the issue (pdf_failed).
 *  7. The entry posts (section G): source ("credit_note", its id, "issued"),
 *     kind "credit_note", dated the credit note's date; each income account
 *     up by its lines added up, in code order (none for an account they net
 *     to zero), sales tax payable up by the tax, receivables down by the
 *     total for the customer. Its memo is "Credit note CN-0001 on INV-1047,
 *     the customer".
 *  8. The credit note and its lines are written once, whole, with the entry
 *     and the PDF's SHA-256; then the application (dated the credit note's
 *     date, from_type "credit_note"), the stored PDF, and one history line.
 *
 * The credit note's id is chosen before it is written, as the next after the
 * largest (DocumentIds::next()), so its entry can name it. **Every writer of
 * credit_notes takes the credit note sequence's lock first**
 * (Numbering::holdSequence(), before its request key is read), carried-in
 * credits included, so no two writers choose the same id.
 */
final class CreditNotes
{
    public const SOURCE_TYPE = 'credit_note';

    public const EVENT = 'issued';

    public const KIND = 'credit_note';

    public const REASON_LIMIT = 500;

    public function __construct(
        private readonly DocumentNumbers $numbers,
        private readonly Posting $posting,
        private readonly InvoicePdfs $pdfs,
        private readonly Settlements $settlements,
        private readonly Lock $lock,
        private readonly Numbering $numbering,
    ) {}

    /**
     * Issue a credit note on an invoice, or return the one this form already
     * issued. $fields: ['credit_date' => ?'YYYY-MM-DD' (today when left out),
     * 'reason' => string, 'lines' => list of lines as DocumentLines reads them].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function issue(Invoice|int $invoice, array $fields, string $requestKey): CreditNote
    {
        RequestKeys::require($requestKey);
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : $invoice;
        // The customer's id is read before the transaction (it never changes), so every read after the locks is the newest.
        $contactId = Invoice::query()->whereKey($invoiceId)->value('contact_id');

        try {
            return DB::transaction(function () use ($invoiceId, $contactId, $fields, $requestKey): CreditNote {
                // The customer's row, then the invoice's, then the key: a second request with the same form waits
                // here and then reads the credit note the first one wrote. (Reading the key first would hold a lock
                // on the gap the first request's row goes into, and the two would stop each other on MySQL and
                // MariaDB.) The customer's row comes first in every invoicing writer (DocumentVoids, CustomerPayments).
                if ($contactId !== null) {
                    Contact::query()->whereKey((int) $contactId)->lockForUpdate()->first();
                }

                $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
                // The credit note sequence, which every writer of credit_notes takes before it reads a key or writes
                // a row (a carried-in credit too), so no two of them hold a lock on the gap a key would go into.
                $this->numbering->holdSequence(DocumentNumbers::CREDIT_NOTE);
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                return $this->write($invoice, $fields, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same form at the same moment: the other request's credit note is the answer. Nothing of this one was written.
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /** The credit note a form issued, if any (a locking read, so it sees the newest committed row). */
    public function byRequestKey(string $requestKey): ?CreditNote
    {
        return CreditNote::query()->where('request_key', $requestKey)->sharedLock()->first();
    }

    /**
     * What a credit note on the invoice would be, worked out as issuing works
     * it out, without writing or locking anything: for the credit note form's
     * Update totals and its confirmation. The lines with their amounts, the
     * figures (null when a line or the date can't be read), the tax (capped at
     * the invoice's tax not yet credited), the total, whether it takes all of
     * the invoice's taxable amount not yet credited (then its tax is exactly
     * the tax not yet credited), what it would apply to the invoice at once,
     * and every refusal issuing would give.
     *
     * @param  array<string, mixed>  $fields  as issue() takes them
     * @return array{date: string, lines: list<array<string, mixed>>, figures: InvoiceFigures|null, tax: int, total: int, taxable_left: int, tax_left: int, takes_all_taxable: bool, applied: int, refusals: list<Refusal>, others: list<CreditNote>}
     */
    public function preview(Invoice $invoice, array $fields): array
    {
        $worked = $this->worked($invoice, $fields);

        if ($worked['figures'] === null) {
            return $worked;
        }

        $refusals = $this->refusals($invoice, $worked['date'], trim((string) ($fields['reason'] ?? '')), $worked['lines'], $worked['figures'], $worked['tax'], $worked['total'], $worked['others']);
        $applied = $refusals === [] ? max(0, min($worked['total'], $this->settlements->lowestOpenBalanceFrom($invoice, $worked['date']))) : 0;

        return ['refusals' => $refusals, 'applied' => $applied] + $worked;
    }

    /**
     * The credit note's lines and figures as issuing works them out (sections
     * D and E), and the refusals of what was typed before any figure: a date
     * that is not one (alone), the reason's length and the lines' own. The
     * figures are null when any of those refuses.
     *
     * @param  array<string, mixed>  $fields
     * @return array{date: string, lines: list<array<string, mixed>>, figures: InvoiceFigures|null, tax: int, total: int, taxable_left: int, tax_left: int, takes_all_taxable: bool, applied: int, refusals: list<Refusal>, others: list<CreditNote>}
     */
    private function worked(Invoice $invoice, array $fields): array
    {
        $refusals = [];
        $date = trim((string) ($fields['credit_date'] ?? Clock::date()));
        $reason = trim((string) ($fields['reason'] ?? ''));
        $none = ['date' => $date, 'lines' => [], 'figures' => null, 'tax' => 0, 'total' => 0, 'taxable_left' => 0, 'tax_left' => 0, 'takes_all_taxable' => false, 'applied' => 0, 'others' => []];

        if (! Dates::isDate($date)) {
            return ['refusals' => [Refusal::of(Reasons::DATE_INVALID)]] + $none;
        }

        if (mb_strlen($reason) > self::REASON_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.');
        }

        $lines = DocumentLines::kept($fields['lines'] ?? [], $refusals, 'A credit note');

        if ($refusals !== []) {
            return ['refusals' => $refusals, 'lines' => $lines] + $none;
        }

        $figures = InvoiceArithmetic::figures($lines, (bool) $invoice->tax_exempt, $invoice->tax_rate_millionths);
        $lines = DocumentLines::withAmounts($lines, $figures);
        $others = $invoice->kind === Invoice::KIND_INVOICE ? $this->settlements->creditNotesOn($invoice->id) : [];
        $taxableLeft = $invoice->taxable_minor - array_sum(array_map(static fn (CreditNote $note): int => $note->taxable_minor, $others));
        $taxLeft = $invoice->tax_minor - array_sum(array_map(static fn (CreditNote $note): int => $note->tax_minor, $others));
        $tax = $figures->tooLarge ? 0 : InvoiceArithmetic::creditNoteTax($figures->taxableMinor, $invoice->tax_rate_millionths, $taxableLeft, $taxLeft);

        return [
            'date' => $date,
            'lines' => $lines,
            'figures' => $figures,
            'tax' => $tax,
            'total' => $figures->subtotalMinor + $tax,
            'taxable_left' => $taxableLeft,
            'tax_left' => $taxLeft,
            'takes_all_taxable' => ! $figures->tooLarge && $invoice->tax_rate_millionths !== null && $figures->taxableMinor > 0 && $figures->taxableMinor >= $taxableLeft,
            'applied' => 0,
            'refusals' => [],
            'others' => $others,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused
     */
    private function write(Invoice $invoice, array $fields, string $requestKey): CreditNote
    {
        $worked = $this->worked($invoice, $fields);

        if ($worked['refusals'] !== [] || $worked['figures'] === null) {
            throw new Refused($worked['refusals']);
        }

        $figures = $worked['figures'];
        [$date, $lines, $tax, $total, $others] = [$worked['date'], $worked['lines'], $worked['tax'], $worked['total'], $worked['others']];
        $reason = trim((string) ($fields['reason'] ?? ''));
        $exempt = (bool) $invoice->tax_exempt;
        $rate = $invoice->tax_rate_millionths;

        $refusals = $this->refusals($invoice, $date, $reason, $lines, $figures, $tax, $total, $others);

        if ($refusals !== []) {
            throw new Refused($refusals);
        }

        $contact = Contact::query()->findOrFail($invoice->contact_id);
        $applied = max(0, min($total, $this->settlements->lowestOpenBalanceFrom($invoice, $date)));
        $seller = Seller::now();

        $creditNote = new CreditNote([
            'kind' => CreditNote::KIND_CREDIT_NOTE,
            'number' => $this->numbers->next(DocumentNumbers::CREDIT_NOTE),
            'contact_id' => $invoice->contact_id,
            'invoice_id' => $invoice->id,
            'credit_date' => $date,
            'reason' => $reason,
            'bill_to_name' => mb_substr($contact->name, 0, 200),
            'bill_to_address' => self::blankToNull($contact->address),
            'bill_to_email' => self::blankToNull($contact->email),
            'seller_name' => $seller['name'],
            'seller_address' => $seller['address'],
            'tax_rate_name' => $invoice->tax_rate_name,
            'tax_rate_millionths' => $rate,
            'tax_exempt' => $exempt,
            'tax_exempt_note' => $exempt ? $invoice->tax_exempt_note : null,
            'subtotal_minor' => $figures->subtotalMinor,
            'taxable_minor' => $figures->taxableMinor,
            'exempt_minor' => $figures->exemptMinor,
            'tax_minor' => $tax,
            'total_minor' => $total,
            'request_key' => $requestKey,
            'issued_at' => Clock::utc(),
            'issued_by' => auth()->id(),
        ]);

        $rows = array_map(static fn (array $line): CreditNoteLine => new CreditNoteLine([
            'line_no' => $line['line_no'],
            'item_id' => $line['item_id'],
            'description' => (string) $line['description'],
            'quantity' => $line['quantity'],
            'unit_price_minor' => $line['unit_price_minor'],
            'amount_minor' => $line['amount_minor'],
            'account_id' => $line['account_id'],
            'taxable' => $line['taxable'],
        ]), array_map(static fn (array $line, int $index): array => ['line_no' => $index + 1] + $line, $lines, array_keys($lines)));

        try {
            $pdf = $this->pdfs->creditNote($creditNote, $rows, $invoice, $applied);
        } catch (PdfException) {
            throw Refused::because(Reasons::PDF_FAILED, 'The credit note\'s PDF could not be made, so it was not issued and no number was used.');
        }

        // Insert-only, so written once, whole. The id is chosen first, so the entry can name it; the credit note
        // sequence's row, locked before anything was read, keeps every other writer of credit_notes waiting.
        $creditNote->id = DocumentIds::next(CreditNote::class);
        $creditNote->pdf_sha256 = hash('sha256', $pdf);

        $batch = History::batch();
        $entry = $this->posting->post($this->entry($creditNote, $figures, $tax, $invoice->number, $contact->name), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for credit note {$creditNote->id} was posted already.");
        }

        $creditNote->entry_id = $entry->id;
        $creditNote->save();

        foreach ($rows as $row) {
            $row->credit_note_id = $creditNote->id;
            $row->save();
        }

        $application = $applied > 0
            ? $this->settlements->apply($invoice->id, InvoiceApplication::FROM_CREDIT_NOTE, $creditNote->id, $applied, $date, $requestKey)
            : null;

        $stored = DocumentStore::store()->put($pdf);

        if ($stored !== $creditNote->pdf_sha256) {
            throw new LogicException('The stored PDF\'s checksum is not the one the credit note keeps.');
        }

        History::record(Action::CREDIT_NOTE_ISSUED, Action::SUBJECT_CREDIT_NOTE, $creditNote->id, null, [
            'number' => $creditNote->number,
            'invoice' => $invoice->number,
            'contact_id' => $invoice->contact_id,
            'credit_date' => $date,
            'reason' => $reason,
            'total_minor' => $total,
            'tax_minor' => $tax,
            'entry' => $entry->number,
            'applied_minor' => $applied,
            'application_id' => $application?->id,
            'kept_as_credit_minor' => $total - $applied,
            'pdf_sha256' => $creditNote->pdf_sha256,
        ], $batch);

        return $creditNote;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<CreditNote>  $others  the invoice's other credit notes, not void
     * @return list<Refusal>
     */
    private function refusals(Invoice $invoice, string $date, string $reason, array $lines, InvoiceFigures $figures, int $tax, int $total, array $others): array
    {
        $refusals = $this->refusalsOn($invoice, $date);

        if ($reason === '') {
            $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Give the reason for the credit note. It is printed on it.');
        }

        array_push($refusals, ...DocumentLines::refusals($lines, $figures, 'The credit note has no lines. Add at least one.'));

        if ($figures->tooLarge) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_TOO_LARGE);
        } elseif ($figures->taxableLinesMinor < 0) {
            $refusals[] = Refusal::of(Reasons::TAXABLE_BELOW_ZERO);
        }

        if ($figures->rateMissing) {
            $refusals[] = Refusal::of(Reasons::NO_TAX_RATE, sprintf('A line is taxable, and %s charged no sales tax rate. Mark the line not taxable.', $invoice->number));
        }

        return [...$refusals, ...$this->totalRefusals($invoice, $date, $lines, $figures, $tax, $total, $others)];
    }

    /**
     * Why a credit note on the invoice, dated $date, would be refused whatever
     * its lines and reason, as issuing would say it, without writing or
     * locking anything: a carried-in or void invoice, a write-off that
     * stands, a date in closed books or before the invoice. Empty when a
     * credit note could be issued.
     *
     * @return list<Refusal>
     */
    public function refusalsOn(Invoice $invoice, string $date): array
    {
        $refusals = [];
        $invoiceDate = Dates::plain((string) $invoice->issue_date);

        if ($invoice->kind !== Invoice::KIND_INVOICE) {
            $refusals[] = Refusal::of(Reasons::CARRIED_IN_ITEM, "{$invoice->number} is a carried-in invoice: it has no lines or entry in Anvil Books, so it takes no credit note. Apply credit to it, or write it off.");
        }

        $void = $this->settlements->voidOf('invoice', $invoice->id);

        if ($void !== null) {
            $refusals[] = Refusal::of(Reasons::INVOICE_VOID, sprintf('%s was voided on %s, so it takes no credit note.', $invoice->number, Dates::words(Dates::plain((string) $void->void_date))));
        }

        $writeOff = $this->settlements->standingWriteOff($invoice->id);

        if ($writeOff !== null) {
            $refusals[] = Refusal::of(Reasons::WRITE_OFF_STANDS, sprintf('A write-off of %s stands (%s). Undo the write-off first.', $invoice->number, Dates::words(Dates::plain((string) $writeOff->write_off_date))));
        }

        $through = $this->lock->closedThrough();

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s. Date the credit note after it.', Dates::words($through)));
        }

        if ($date < $invoiceDate) {
            $refusals[] = Refusal::of(Reasons::CREDIT_NOTE_BEFORE_INVOICE, sprintf('%s is dated %s. Date the credit note on or after it.', $invoice->number, Dates::words($invoiceDate)));
        }

        return $refusals;
    }

    /**
     * The refusals of the credit note's total and the accounts it posts to.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<CreditNote>  $others
     * @return list<Refusal>
     */
    private function totalRefusals(Invoice $invoice, string $date, array $lines, InvoiceFigures $figures, int $tax, int $total, array $others): array
    {
        $refusals = [];

        if ($lines !== [] && $figures->complete && ! $figures->tooLarge && $total <= 0) {
            $refusals[] = Refusal::of(Reasons::TOTAL_NOT_ABOVE_ZERO, 'The credit note\'s total is $0.00 or less. A credit note gives back more than nothing.');
        }

        if ($lines !== [] && $figures->complete && ! $figures->tooLarge && $total > 0) {
            $over = $this->over($invoice, $date, $total, $others);

            if ($over !== null) {
                $refusals[] = $over;
            }
        }

        if (LedgerAccount::query()->where('role', 'receivables')->doesntExist()) {
            $refusals[] = Refusal::of(Reasons::NO_RECEIVABLES_ACCOUNT);
        }

        if ($tax !== 0 && LedgerAccount::query()->where('role', 'sales_tax_payable')->doesntExist()) {
            $refusals[] = Refusal::of(Reasons::NO_SALES_TAX_ACCOUNT);
        }

        return $refusals;
    }

    /**
     * The refusal of a credit note larger than its invoice, measured on its
     * date and on every later date on which another credit note on the
     * invoice is dated or voided; null when it fits on all of them.
     *
     * @param  list<CreditNote>  $others
     */
    private function over(Invoice $invoice, string $date, int $total, array $others): ?Refusal
    {
        $voids = [];
        $dates = [$date];

        foreach ($others as $other) {
            $dates[] = Dates::plain((string) $other->credit_date);
            $void = $this->settlements->voidOf('credit_note', $other->id);
            $voids[$other->id] = $void === null ? null : Dates::plain((string) $void->void_date);

            if ($voids[$other->id] !== null) {
                $dates[] = $voids[$other->id];
            }
        }

        foreach (array_unique($dates) as $on) {
            if ($on < $date) {
                continue;
            }

            $earlier = 0;
            $numbers = [];

            foreach ($others as $other) {
                if (Dates::plain((string) $other->credit_date) <= $on && ($voids[$other->id] === null || $voids[$other->id] > $on)) {
                    $earlier += $other->total_minor;
                    $numbers[] = $other->number;
                }
            }

            if ($earlier + $total > $invoice->total_minor) {
                $sentence = $earlier === 0
                    ? sprintf('Its total, %s, is more than %s\'s total, %s.', Money::ofMinor($total)->format(), $invoice->number, Money::ofMinor($invoice->total_minor)->format())
                    : sprintf('Its total, %s, with the %s of %s, is more than %s\'s total, %s.', Money::ofMinor($total)->format(), Money::ofMinor($earlier)->format(), implode(' and ', $numbers), $invoice->number, Money::ofMinor($invoice->total_minor)->format());

                return Refusal::of(Reasons::CREDIT_NOTE_OVER_INVOICE, $sentence.' '.Reasons::sentence(Reasons::CREDIT_NOTE_OVER_INVOICE));
            }
        }

        return null;
    }

    /** The entry a credit note posts (section G): the invoice's posting in part turned around. */
    private function entry(CreditNote $creditNote, InvoiceFigures $figures, int $tax, string $invoiceNumber, string $customer): EntryInput
    {
        $roles = LedgerAccount::query()->whereIn('role', ['receivables', 'sales_tax_payable'])->pluck('id', 'role')->all();
        $codes = LedgerAccount::query()->whereIn('id', array_keys($figures->byAccount))->pluck('code', 'id')->all();
        $income = $figures->byAccount;
        uksort($income, static fn (int $a, int $b): int => strcmp((string) $codes[$a], (string) $codes[$b]));

        $lines = [];

        foreach ($income as $accountId => $net) {
            if ($net !== 0) {
                $lines[] = new LineInput($accountId, $net);
            }
        }

        if ($tax !== 0) {
            $lines[] = new LineInput((int) $roles['sales_tax_payable'], $tax);
        }

        $lines[] = new LineInput((int) $roles['receivables'], -$creditNote->total_minor, $creditNote->contact_id);

        return new EntryInput(
            new Source(self::SOURCE_TYPE, $creditNote->id, self::EVENT),
            Dates::plain((string) $creditNote->credit_date),
            mb_substr("Credit note {$creditNote->number} on {$invoiceNumber}, {$customer}", 0, 500),
            self::KIND,
            $lines,
        );
    }

    private static function blankToNull(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }
}
