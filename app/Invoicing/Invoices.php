<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Platform\Pdf\PdfException;
use App\Estimates\CopiedDrafts;
use App\History\Action;
use App\History\History;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Issuing an invoice (the invoicing plan's sections C, G and H): a draft
 * becomes an issued invoice, its number, its entry and its stored PDF, in one
 * database transaction, all or nothing (the caller's when one is open; then
 * a savepoint, and nothing commits here).
 *
 *  1. The draft's row is locked. A draft already issued returns its invoice:
 *     issuing twice (a double click, a retried request, two requests at
 *     once) gives one invoice. The second request waits on the lock and then
 *     reads the invoice the first one wrote. Then the customer's row is
 *     locked, before the invoice sequence and the ledger. When the draft was
 *     copied from an estimate of theirs and they are not a customer yet, they
 *     are marked one once all three are held, before anything is asked (R214):
 *     a refusal takes the mark back with everything else. No other draft marks
 *     anyone.
 *  2. Every reason in InvoiceDrafts::view() refuses it (Refused, with all of
 *     them), and so does a draft changed since the version the person saw.
 *  3. The next number of the "invoice" sequence is taken, only now.
 *  4. The invoice is made with copies of everything that must not change: the
 *     customer's billing name, address and email, the exemption and its
 *     note, the rate in force on the issue date, the business's name and
 *     address, every total; and its lines.
 *  5. The PDF is made from those rows before they are written
 *     (InvoicePdfs::issued()), because the invoice is insert-only and keeps
 *     the PDF's SHA-256; a failed render refuses the issue (pdf_failed).
 *  6. The entry posts through the ledger (section G): source ("invoice", the
 *     invoice's id, "issued"), kind "invoice", dated the issue date;
 *     receivables up by the total for the customer, each income account down
 *     by its lines added up, in code order (none for an account they net to
 *     zero), sales tax payable down by the tax when there is any. The
 *     invoice's id is chosen before it is written (the next after the
 *     largest, DocumentIds::next()), so the entry can name it and the invoice
 *     can be written once, whole, with its entry. Every writer of invoices
 *     holds the invoice sequence's lock and then the ledger's by then.
 *  7. The invoice and its lines are written. The PDF is stored in the
 *     "documents" store last, after everything that can be refused, so a
 *     refusal leaves no file behind.
 *  8. The draft names its invoice (its last change, under a unique key, and
 *     only if no other request did it first), and one history line is added
 *     (the entry's own line shares its batch, and so does the one that says
 *     which invoice made the contact a customer, when it did).
 *
 * A refusal or any failure rolls everything back: no row, no number, no
 * entry, no file.
 */
final class Invoices
{
    public const SOURCE_TYPE = 'invoice';

    public const EVENT = 'issued';

    public const KIND = 'invoice';

    public function __construct(
        private readonly InvoiceDrafts $drafts,
        private readonly DocumentNumbers $numbers,
        private readonly Posting $posting,
        private readonly InvoicePdfs $pdfs,
        private readonly Numbering $numbering,
        private readonly CopiedDrafts $copied,
    ) {}

    /**
     * Issue a draft, or return the invoice it already became. With $version,
     * a draft changed since that version is refused.
     *
     * @throws Refused nothing was written
     */
    public function issue(InvoiceDraft|int $draft, ?int $version = null): Invoice
    {
        return DB::transaction(function () use ($draft, $version): Invoice {
            $draft = $this->drafts->lockedDraft($draft);

            if ($draft->isIssued()) {
                return Invoice::query()->findOrFail($draft->issued_invoice_id);
            }

            if ($version !== null && $draft->version !== $version) {
                throw Refused::because(Reasons::DRAFT_CHANGED_ELSEWHERE);
            }

            // The customer's row, before the sequence and the ledger: the invoice's and its entry's foreign keys ask
            // for it, and a payment or a void of the same customer's holds it while it waits for the ledger. After
            // the draft, as saving a draft asks for the two (the draft, then its customer by foreign key).
            $held = $draft->contact_id === null ? null : Contact::query()->whereKey($draft->contact_id)->lockForUpdate()->first();

            // The lock date and the invoicing start date are read under the ledger's lock, taken in the lock order
            // (the draft, the customer, the invoice sequence, the ledger), so a close or a start date set at the same
            // moment waits for this issue or is seen by it: the very first invoice cannot pass a start date by.
            $this->numbering->holdSequence(DocumentNumbers::INVOICE);
            $this->numbering->holdLedger();

            // Before the view, which asks for a customer. Read plainly, so not before the ledger is held.
            $makesCustomer = $this->copied->makesACustomer($draft, $held);

            if ($makesCustomer) {
                $held?->forceFill(['is_customer' => true])->save();
            }

            $view = $this->drafts->view($draft, locking: true);

            if (! $view->canIssue()) {
                throw new Refused($view->refusals);
            }

            /** @var Contact $contact the view refused a draft without one */
            $contact = $view->contact;
            $issuedAt = Clock::utc();
            $seller = Seller::now();
            $figures = $view->figures;

            $invoice = new Invoice([
                'kind' => Invoice::KIND_INVOICE,
                'number' => $this->numbers->next(DocumentNumbers::INVOICE),
                'contact_id' => $contact->id,
                'issue_date' => $view->issueDate,
                'due_date' => $view->dueDate,
                'terms_days' => $view->termsDays,
                'bill_to_name' => mb_substr($contact->name, 0, 200),
                'bill_to_address' => self::blankToNull($contact->address),
                'bill_to_email' => self::blankToNull($contact->email),
                'seller_name' => $seller['name'],
                'seller_address' => $seller['address'],
                'tax_rate_name' => $view->rate?->name,
                'tax_rate_millionths' => $view->rate === null ? null : (int) $view->rate->rate_millionths,
                'tax_exempt' => (bool) $contact->tax_exempt,
                'tax_exempt_note' => $contact->tax_exempt ? $contact->tax_exempt_note : null,
                'subtotal_minor' => $figures->subtotalMinor,
                'taxable_minor' => $figures->taxableMinor,
                'exempt_minor' => $figures->exemptMinor,
                'tax_minor' => $figures->taxMinor,
                'total_minor' => $figures->totalMinor,
                'note' => $draft->note,
                'memo' => $draft->memo,
                'issued_at' => $issuedAt,
                'issued_by' => auth()->id(),
            ]);

            $lines = array_map(static fn (array $line): InvoiceLine => new InvoiceLine([
                'line_no' => $line['line_no'],
                'item_id' => $line['item_id'],
                'description' => (string) $line['description'],
                'quantity' => $line['quantity'],
                'unit_price_minor' => $line['unit_price_minor'],
                'amount_minor' => $line['amount_minor'],
                'account_id' => $line['account_id'],
                'taxable' => $line['taxable'],
            ]), $view->lines);

            try {
                $pdf = $this->pdfs->issued($invoice, $lines);
            } catch (PdfException) {
                throw Refused::because(Reasons::PDF_FAILED);
            }

            // The invoice is insert-only, so it is written once, whole: with its entry and its PDF's checksum.
            // Its entry's source names the invoice's id, so the id is chosen first. The invoice sequence's row,
            // locked before anything was read, keeps every other writer of invoices waiting until this one ends.
            $invoice->id = DocumentIds::next(Invoice::class);
            $invoice->pdf_sha256 = hash('sha256', $pdf);

            $batch = History::batch();
            $entry = $this->posting->post($this->entry($invoice, $figures, $contact->name), [], $batch);

            if (! $entry->wasRecentlyCreated) {
                throw new LogicException("An entry for invoice {$invoice->id} was posted already.");
            }

            $invoice->entry_id = $entry->id;
            $invoice->save();

            foreach ($lines as $line) {
                $line->invoice_id = $invoice->id;
                $line->save();
            }

            $stored = DocumentStore::store()->put($pdf);

            if ($stored !== $invoice->pdf_sha256) {
                throw new LogicException('The stored PDF\'s checksum is not the one the invoice keeps.');
            }

            self::markIssued($draft, $invoice->id);

            History::record(Action::INVOICE_ISSUED, Action::SUBJECT_INVOICE, $invoice->id, null, [
                'number' => $invoice->number,
                'draft_id' => $draft->id,
                'contact_id' => $contact->id,
                'issue_date' => $view->issueDate,
                'due_date' => $view->dueDate,
                'total_minor' => $invoice->total_minor,
                'tax_minor' => $invoice->tax_minor,
                'entry' => $entry->number,
                'pdf_sha256' => $invoice->pdf_sha256,
            ], $batch);

            if ($makesCustomer) {
                History::record(Action::CONTACT_BECAME_CUSTOMER, Action::SUBJECT_CONTACT, $contact->id, ['is_customer' => false], [
                    'is_customer' => true,
                    'invoice_id' => $invoice->id,
                    'number' => $invoice->number,
                ], $batch);
            }

            return $invoice;
        });
    }

    /**
     * The draft names its invoice: its last change, under the unique key on
     * issued_invoice_id, and only while no other request has done it. (Drafts
     * are not insert-only; the invoice is.)
     */
    private static function markIssued(InvoiceDraft $draft, int $invoiceId): void
    {
        $marked = InvoiceDraft::query()->whereKey($draft->id)->whereNull('issued_invoice_id')->toBase()->update([
            'issued_invoice_id' => $invoiceId,
            'version' => $draft->version + 1,
            'updated_at' => Clock::utc(),
        ]);

        if ($marked !== 1) {
            throw new LogicException('The draft was issued by another request while this one held its lock.');
        }
    }

    /** The entry an issued invoice posts (section G). */
    private function entry(Invoice $invoice, InvoiceFigures $figures, string $customer): EntryInput
    {
        $roles = LedgerAccount::query()->whereIn('role', ['receivables', 'sales_tax_payable'])->pluck('id', 'role')->all();
        $codes = LedgerAccount::query()->whereIn('id', array_keys($figures->byAccount))->pluck('code', 'id')->all();
        $income = $figures->byAccount;
        uksort($income, static fn (int $a, int $b): int => strcmp((string) $codes[$a], (string) $codes[$b]));

        $lines = [new LineInput((int) $roles['receivables'], $figures->totalMinor, $invoice->contact_id)];

        foreach ($income as $accountId => $net) {
            if ($net !== 0) {
                $lines[] = new LineInput($accountId, -$net);
            }
        }

        if ($figures->taxMinor !== 0) {
            $lines[] = new LineInput((int) $roles['sales_tax_payable'], -$figures->taxMinor);
        }

        return new EntryInput(
            new Source(self::SOURCE_TYPE, $invoice->id, self::EVENT),
            $invoice->issue_date,
            mb_substr("Invoice {$invoice->number}, {$customer}", 0, 500),
            self::KIND,
            $lines,
        );
    }

    private static function blankToNull(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }
}
