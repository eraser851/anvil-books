<?php

namespace App\Estimates;

use Anvil\Core\Clock;
use Anvil\Platform\Pdf\PdfException;
use App\History\Action;
use App\History\History;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentStore;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Seller;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\EstimateLine;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Issuing an estimate (section P of the plan for 0.13): a draft becomes an
 * issued estimate, its number and its stored PDF, in one database
 * transaction, all or nothing (the caller's when one is open; then a
 * savepoint, and nothing commits here). It is App\Invoicing\Invoices::issue()
 * without an entry: an estimate is an offer, so it posts nothing and the books
 * are the same before and after.
 *
 *  1. The draft's row is locked. A draft already issued returns its estimate,
 *     so issuing twice, or at the same moment, gives one estimate and uses one
 *     number. Then the contact's row is locked, then the row of the estimate
 *     it is to replace, if it names one, and then the estimate sequence: an
 *     invoice's order, with the estimate's sequence where the invoice's is.
 *     The ledger, which comes last in that order, is not held:
 *     nothing is posted, and neither the lock date nor a start date is read.
 *  2. A draft changed since the version the person saw is refused, and so is
 *     one that any reason in EstimateDrafts::view() stops, with all of them.
 *  3. The next number of the "estimate" sequence is taken, only now.
 *  4. The estimate is made with copies of everything that must not change: the
 *     contact's name, address and email and the exemption, the business's name
 *     and address, as they stand now; the rate in force on the estimate's own
 *     date, not on the day it is issued; every total; and its lines.
 *  5. The PDF is made from those rows before they are written, once
 *     (InvoicePdfs::estimate()); a failed render refuses the issue
 *     (pdf_failed). The rows are written, and the PDF is stored last, so a
 *     refusal leaves no file behind.
 *  6. The draft names its estimate, its last change, and one history line is
 *     added.
 *
 * A draft that names an estimate to replace has it carried onto the new
 * estimate, and from this moment the old one reads replaced
 * (EstimateReader). The old one's row, held from step 1, is what a second
 * replacement and an answer (EstimateAnswers) wait for, so the second of two
 * is refused by name in step 2 and uses no number. A copy of its lines to an
 * invoice (EstimateCopies) holds the contact and the old one's row as this does:
 * copied first, it is not replaced; replaced first, it is not copied. The unique key on
 * replaces_estimate_id says the same in the database.
 */
final class Estimates
{
    public function __construct(
        private readonly EstimateDrafts $drafts,
        private readonly DocumentNumbers $numbers,
        private readonly Numbering $numbering,
        private readonly InvoicePdfs $pdfs,
    ) {}

    /**
     * What issuing the draft now would do, for the question before it: the
     * draft as the server reads it, why it would be refused, and the number it
     * would take. It writes nothing, takes no number and makes no PDF.
     *
     * @throws Refused the draft is issued, or was changed since $version
     */
    public function preview(EstimateDraft|int $draft, int $version): EstimatePreview
    {
        $draft = EstimateDraft::query()->findOrFail($draft instanceof EstimateDraft ? $draft->id : $draft);
        EstimateDrafts::refuseIfIssued($draft);
        EstimateDrafts::refuseIfChanged($draft, $version);

        return new EstimatePreview($this->drafts->view($draft), $this->numbers->peek(DocumentNumbers::ESTIMATE));
    }

    /**
     * Issue a draft, or return the estimate it already became. With $version,
     * a draft changed since that version is refused.
     *
     * @throws Refused nothing was written
     */
    public function issue(EstimateDraft|int $draft, ?int $version = null): Estimate
    {
        return DB::transaction(function () use ($draft, $version): Estimate {
            $draft = $this->drafts->lockedDraft($draft);

            if ($draft->isIssued()) {
                return Estimate::query()->findOrFail($draft->issued_estimate_id);
            }

            if ($version !== null) {
                EstimateDrafts::refuseIfChanged($draft, $version);
            }

            if ($draft->contact_id !== null) {
                Contact::query()->whereKey($draft->contact_id)->lockForUpdate()->first();
            }

            // Held before anything is read of it: whether it is replaced already is asked in the draft's view below.
            if ($draft->replaces_estimate_id !== null) {
                Estimate::query()->whereKey($draft->replaces_estimate_id)->lockForUpdate()->first();
            }

            $this->numbering->holdSequence(DocumentNumbers::ESTIMATE);
            $view = $this->drafts->view($draft);

            if (! $view->canIssue()) {
                throw new Refused($view->refusals);
            }

            /** @var Contact $contact the view refused a draft without one */
            $contact = $view->contact;
            $seller = Seller::now();
            $figures = $view->figures;

            $estimate = new Estimate([
                'number' => $this->numbers->next(DocumentNumbers::ESTIMATE),
                'contact_id' => $contact->id,
                'estimate_date' => $view->estimateDate,
                'good_until' => $view->goodUntil,
                'replaces_estimate_id' => $draft->replaces_estimate_id,
                'to_name' => mb_substr($contact->name, 0, 200),
                'to_address' => self::blankToNull($contact->address),
                'to_email' => self::blankToNull($contact->email),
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
                'introduction' => $draft->introduction,
                'notes' => $draft->notes,
                'terms' => $draft->terms,
                'issued_at' => Clock::utc(),
                'issued_by' => auth()->id(),
            ]);
            $lines = array_map(static fn (array $line): EstimateLine => new EstimateLine($line), $view->lines);

            try {
                $pdf = $this->pdfs->estimate($estimate, $lines);
            } catch (PdfException) {
                throw Refused::because(Reasons::PDF_FAILED, 'The estimate\'s PDF could not be made, so the estimate was not issued and no number was used.');
            }

            // Insert-only, so it is written once, whole, with its PDF's checksum.
            $estimate->pdf_sha256 = hash('sha256', $pdf);
            $estimate->save();

            foreach ($lines as $line) {
                $line->estimate_id = $estimate->id;
                $line->save();
            }

            if (DocumentStore::store()->put($pdf) !== $estimate->pdf_sha256) {
                throw new LogicException('The stored PDF\'s checksum is not the one the estimate keeps.');
            }

            self::markIssued($draft, $estimate->id);

            History::record(Action::ESTIMATE_ISSUED, Action::SUBJECT_ESTIMATE, $estimate->id, null, [
                'number' => $estimate->number,
                'draft_id' => $draft->id,
                'contact_id' => $contact->id,
                'estimate_date' => $view->estimateDate,
                'good_until' => $view->goodUntil,
                'replaces_estimate_id' => $estimate->replaces_estimate_id,
                'total_minor' => $estimate->total_minor,
                'tax_minor' => $estimate->tax_minor,
                'pdf_sha256' => $estimate->pdf_sha256,
            ]);

            return $estimate;
        });
    }

    /** The draft names its estimate: its last change, and only while no other request has done it. */
    private static function markIssued(EstimateDraft $draft, int $estimateId): void
    {
        $marked = EstimateDraft::query()->whereKey($draft->id)->whereNull('issued_estimate_id')->toBase()->update([
            'issued_estimate_id' => $estimateId,
            'version' => $draft->version + 1,
            'updated_at' => Clock::utc(),
        ]);

        if ($marked !== 1) {
            throw new LogicException('The draft was issued by another request while this one held its lock.');
        }
    }

    private static function blankToNull(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }
}
