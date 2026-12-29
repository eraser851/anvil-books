<?php

namespace App\Estimates;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\RequestKeys;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateInvoicing;
use App\Models\EstimateLine;
use App\Models\InvoiceDraft;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Copying an estimate to an invoice (section P of the plan for 0.13): the whole
 * of it, or chosen lines, become a new invoice draft made through
 * App\Invoicing\InvoiceDrafts, and one row of estimate_invoicings for each line
 * says where it went. It posts nothing: the draft posts when invoicing issues
 * it, as any other does, and can be changed or discarded until then.
 *
 * The draft is for the estimate's contact, is dated today, has the install's
 * note for new invoices, and has each line's item, description, quantity, unit
 * price, account and taxable choice as the estimate has them. The estimate's
 * introduction, notes and terms are not copied, and neither is its tax: the
 * draft's is worked out at the rate of its own date.
 *
 * Refused, with every reason at once and nothing written: no line chosen
 * (no_lines_chosen); a line that is not the estimate's (unknown_estimate_line);
 * a line that counts as invoiced (LinePlaces) without the tick that takes it
 * again (line_taken); an estimate whose last answer is declined or withdrawn
 * (estimate_declined_or_withdrawn), until a new answer is recorded; and a
 * replaced one (estimate_replaced). One with no answer, or out of date, may be
 * copied. The tick is not kept: two rows for one line say it was taken again.
 *
 * toInvoiceDraft() is one transaction (the caller's when one is open, which must
 * have read nothing before). The locks, in this order: the estimate's contact,
 * the estimate, the ledger. Why it stops nobody who waits for it in turn:
 *
 *  - Estimates::issue() takes its draft, the contact, the estimate it replaces,
 *    and the estimates' sequence, so it too asks for the contact first; whichever
 *    is second waits and is refused by name or finds the estimate as it is.
 *  - EstimateAnswers::record() takes the estimate and nothing after it.
 *  - Invoices::issue() and InvoiceDrafts take an invoice draft, then its contact
 *    (then the invoices' sequence and the ledger). This holds the contact and
 *    asks for no draft that is there: the first copy's draft is read plainly.
 *  - A void takes the contact, the invoice and the ledger.
 *
 * The ledger is held though nothing posts, as App\Recurring\ScheduleDocuments
 * holds it to write a draft: InvoiceDrafts::create() looks for its form key with
 * a lock, which on MySQL and MariaDB locks the space where the key would go, and
 * two copies for two contacts could each stop the other's row.
 *
 * The request key is read once all are held, before anything is asked: the form
 * sent twice, at the same moment too, gives the first draft, issued or not, with
 * no tick asked for. If that draft was discarded since, the form is refused
 * (copied_draft_discarded): it does not make a second one.
 */
final class EstimateCopies
{
    public function __construct(
        private readonly InvoiceDrafts $drafts,
        private readonly EstimateReader $reader,
        private readonly Numbering $numbering,
    ) {}

    /**
     * What toInvoiceDraft() would do now. It writes and locks nothing. With no
     * lines given, as the page opens: every line that is left is chosen, and
     * only what stops the estimate itself is a refusal.
     *
     * @param  list<int>|null  $lines  line numbers of the estimate
     */
    public function preview(Estimate|int $estimate, ?array $lines = null, bool $again = false): CopyPreview
    {
        $reading = $this->reader->of($estimate instanceof Estimate ? $estimate : Estimate::query()->findOrFail($estimate));

        if ($lines === null) {
            $left = array_filter($reading->lines, static fn (EstimateLineReading $line): bool => ! $line->isInvoiced());

            return new CopyPreview($reading, array_values(array_map(static fn (EstimateLineReading $line): int => $line->line->line_no, $left)), Clock::date(), self::refusalsOfTheEstimate($reading));
        }

        return new CopyPreview($reading, self::inOrder($reading, $lines), Clock::date(), self::refusals($reading, $lines, $again));
    }

    /**
     * Copy lines to a new invoice draft, or return the draft this form made.
     *
     * @param  list<int>  $lines  line numbers of the estimate; all of them for the whole estimate
     * @param  bool  $again  the tick: take a line that counts as invoiced once more
     *
     * @throws Refused nothing was written
     */
    public function toInvoiceDraft(Estimate|int $estimate, array $lines, bool $again, string $requestKey): InvoiceDraft
    {
        RequestKeys::require($requestKey);
        // Read before the transaction, so that nothing in it is read before the locks. The column never changes.
        $estimate = $estimate instanceof Estimate ? $estimate : Estimate::query()->findOrFail($estimate);

        return DB::transaction(function () use ($estimate, $lines, $again, $requestKey): InvoiceDraft {
            Contact::query()->whereKey($estimate->contact_id)->lockForUpdate()->firstOrFail();
            $estimate = Estimate::query()->whereKey($estimate->id)->lockForUpdate()->firstOrFail();
            $this->numbering->holdLedger();
            $first = self::byRequestKey($requestKey, $estimate->id);

            if ($first !== null) {
                return $first;
            }

            $reading = $this->reader->of($estimate);
            $refusals = self::refusals($reading, $lines, $again);

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            return $this->write($reading, self::inOrder($reading, $lines), $requestKey);
        });
    }

    /** @param list<int> $chosen */
    private function write(EstimateReading $reading, array $chosen, string $requestKey): InvoiceDraft
    {
        $estimate = $reading->estimate;
        $lines = array_values(array_map(
            static fn (EstimateLineReading $line): EstimateLine => $line->line,
            array_filter($reading->lines, static fn (EstimateLineReading $line): bool => in_array($line->line->line_no, $chosen, true)),
        ));

        $draft = $this->drafts->create([
            'contact_id' => $estimate->contact_id,
            'lines' => array_map(static fn (EstimateLine $line): array => [
                'item_id' => $line->item_id,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price_minor' => $line->unit_price_minor,
                'account_id' => $line->account_id,
                'taxable' => (bool) $line->taxable,
            ], $lines),
        ], RequestKeys::asFormKey($requestKey));

        if (! $draft->wasRecentlyCreated) {
            throw new InvalidArgumentException('That request key was used for an invoice draft that was not copied from this estimate.');
        }

        foreach ($lines as $index => $line) {
            EstimateInvoicing::query()->create([
                'estimate_line_id' => $line->id,
                'invoice_draft_id' => $draft->id,
                'draft_line_no' => $index + 1,
                'request_key' => $requestKey,
                'recorded_at' => Clock::utc(),
                'recorded_by' => auth()->id(),
            ]);
        }

        History::record(Action::ESTIMATE_COPIED_TO_INVOICE, Action::SUBJECT_ESTIMATE, $estimate->id, null, [
            'number' => $estimate->number,
            'invoice_draft_id' => $draft->id,
            'lines' => $chosen,
        ]);

        return $draft;
    }

    /**
     * The draft the form made. Read plainly: whoever issues or saves that draft
     * holds its row and may wait for the contact, which is held here.
     *
     * @throws Refused the draft was discarded
     */
    private static function byRequestKey(string $requestKey, int $estimateId): ?InvoiceDraft
    {
        $row = EstimateInvoicing::query()->where('request_key', $requestKey)->orderBy('id')->first();

        if ($row === null) {
            return null;
        }

        if ((int) EstimateLine::query()->whereKey($row->estimate_line_id)->value('estimate_id') !== $estimateId) {
            throw new InvalidArgumentException('That request key was used to copy another estimate.');
        }

        $draft = InvoiceDraft::query()->find($row->invoice_draft_id);

        return $row->isTo($draft) ? $draft : throw Refused::because(Reasons::COPIED_DRAFT_DISCARDED);
    }

    /**
     * @param  array<mixed>  $lines
     * @return list<Refusal>
     */
    private static function refusals(EstimateReading $reading, array $lines, bool $again): array
    {
        $refusals = self::refusalsOfTheEstimate($reading);
        $number = $reading->estimate->number;

        if ($lines === []) {
            $refusals[] = Refusal::of(Reasons::NO_LINES_CHOSEN);
        }

        $own = array_map(static fn (EstimateLineReading $line): int => $line->line->line_no, $reading->lines);

        if (array_filter($lines, static fn (mixed $line): bool => ! in_array($line, $own, true)) !== []) {
            $refusals[] = Refusal::of(Reasons::UNKNOWN_ESTIMATE_LINE, "A line chosen is not a line of {$number}.");
        }

        foreach ($again ? [] : $reading->lines as $line) {
            if ($line->isInvoiced() && in_array($line->line->line_no, $lines, true)) {
                $refusals[] = Refusal::of(Reasons::LINE_TAKEN, '"'.Str::limit($line->line->description, 100)."\" is on {$line->words()} already. Leave it out, or tick \"Take a line again that is invoiced already\".", $line->line->line_no);
            }
        }

        return $refusals;
    }

    /** @return list<Refusal> why no line of the estimate may be copied now */
    private static function refusalsOfTheEstimate(EstimateReading $reading): array
    {
        $number = $reading->estimate->number;

        return match (true) {
            $reading->mayBeInvoiced() => [],
            $reading->replacedBy !== null => [Refusal::of(Reasons::ESTIMATE_REPLACED, "{$number} was replaced by {$reading->replacedBy->number}, so it is not copied to an invoice. Make the invoice from {$reading->replacedBy->number}.")],
            default => [Refusal::of(Reasons::ESTIMATE_DECLINED_OR_WITHDRAWN, "{$number} was {$reading->state->value}, so it is not copied to an invoice. Record a new answer first.")],
        };
    }

    /**
     * The lines chosen that are the estimate's, each once, in its order.
     *
     * @param  array<mixed>  $lines
     * @return list<int>
     */
    private static function inOrder(EstimateReading $reading, array $lines): array
    {
        $own = array_map(static fn (EstimateLineReading $line): int => $line->line->line_no, $reading->lines);

        return array_values(array_filter($own, static fn (int $no): bool => in_array($no, $lines, true)));
    }
}
