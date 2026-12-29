<?php

namespace App\Estimates;

use Anvil\Core\Clock;
use App\History\Action;
use App\Invoicing\DocumentVoids;
use App\Invoicing\RequestKeys;
use App\Models\DocumentVoid;
use App\Models\EstimateInvoicing;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Where the lines of estimates went (section P of the plan for 0.13): worked
 * out from estimate_invoicings and invoicing's own rows, and never stored.
 *
 * A line is on the invoice draft it was copied to while that draft is there,
 * and then on the invoice the draft became (invoice_drafts.issued_invoice_id),
 * until that invoice is void. A discarded draft is no place at all. What the
 * draft's or the invoice's lines say is not asked: a line taken is taken whole,
 * whatever was typed over, moved or removed after the copy.
 *
 * "Void and copy to a new draft" corrects an invoice, so the line goes on to the
 * new draft (the one with the void's own form key) and what becomes of it, as
 * the answer to a schedule's date does (App\Recurring\CopyAnswers). Without
 * that the line would read as left while it stands on the corrected draft, and
 * could be invoiced twice with no tick.
 *
 * As a day stood at its end, only what was recorded by then counts, on the
 * install's clock. A draft that was discarded later still counted then; the
 * history says when it was discarded. (One made by "Void and copy" and discarded
 * later is not shown on an earlier day: nothing left says what it was a copy of.)
 */
final class LinePlaces
{
    /**
     * @param  list<int>  $estimateIds
     * @param  string|null  $day  as that day stood at its end; null for now
     * @return array<int, list<LinePlace>> by the estimate line's id, in the order they were copied; a line that went nowhere is left out
     */
    public function of(array $estimateIds, ?string $day = null): array
    {
        $byThen = static fn (?CarbonImmutable $moment): bool => $day === null || ($moment !== null && self::day($moment) <= $day);
        $copied = EstimateInvoicing::query()
            ->join('estimate_lines', 'estimate_lines.id', '=', 'estimate_invoicings.estimate_line_id')
            ->whereIn('estimate_lines.estimate_id', $estimateIds)
            ->orderBy('estimate_invoicings.id')->get('estimate_invoicings.*')
            ->filter(static fn (EstimateInvoicing $row): bool => $byThen($row->recorded_at));

        if ($copied->isEmpty()) {
            return [];
        }

        $drafts = InvoiceDraft::query()->whereIn('id', $copied->pluck('invoice_draft_id')->unique()->values()->all())->get()->keyBy('id');
        [$invoices, $voids, $corrected] = self::whatBecameOf($drafts);
        $discarded = $day === null ? new Collection : self::discards($copied->reject(static fn (EstimateInvoicing $row): bool => $row->isTo($drafts->get($row->invoice_draft_id))));
        $places = [];

        foreach ($copied as $row) {
            $draft = $drafts->get($row->invoice_draft_id);

            if (! $row->isTo($draft)) {
                $gone = $discarded->get($row->invoice_draft_id)?->first(static fn (HistoryEntry $line): bool => $line->happened_at->greaterThanOrEqualTo($row->recorded_at));

                if ($gone !== null && ! $byThen($gone->happened_at)) {
                    $places[$row->estimate_line_id][] = new LinePlace($row, $row->invoice_draft_id, self::day($row->recorded_at), null, null);
                }

                continue;
            }

            while ($draft !== null && $byThen($draft->created_at?->toImmutable())) {
                $invoice = $invoices->get($draft->issued_invoice_id);
                $invoice = $invoice !== null && $byThen($invoice->issued_at) ? $invoice : null;
                $void = $invoice === null ? null : $voids->get($invoice->id);
                $void = $void !== null && $byThen($void->voided_at) ? $void : null;
                $places[$row->estimate_line_id][] = new LinePlace($row, $draft->id, self::day($draft->created_at), $invoice, $void);
                $draft = $void === null ? null : $corrected->get(RequestKeys::asFormKey($void->request_key));
            }
        }

        return $places;
    }

    /**
     * The invoices drafts became, those invoices' voids, and the drafts copied
     * from the void ones with what became of them in turn.
     *
     * @param  Collection<int, InvoiceDraft>  $drafts
     * @return array{Collection<int, Invoice>, Collection<int, DocumentVoid>, Collection<string, InvoiceDraft>} by id, by the invoice's id, and by form key
     */
    private static function whatBecameOf(Collection $drafts): array
    {
        [$invoices, $voids, $corrected] = [new Collection, new Collection, new Collection];

        while (($issued = $drafts->pluck('issued_invoice_id')->filter()->unique()->values()->all()) !== []) {
            $invoices = $invoices->union(Invoice::query()->whereIn('id', $issued)->get()->keyBy('id'));
            $void = DocumentVoid::query()->where('document_type', DocumentVoids::INVOICE)->whereIn('document_id', $issued)->get()->keyBy('document_id');
            $voids = $voids->union($void);
            $keys = $void->map(static fn (DocumentVoid $of): string => RequestKeys::asFormKey($of->request_key))->values()->all();
            $drafts = $keys === [] ? new Collection : InvoiceDraft::query()->whereIn('form_key', $keys)->get();
            $corrected = $corrected->union($drafts->keyBy('form_key'));
        }

        return [$invoices, $voids, $corrected];
    }

    /**
     * The history lines that say drafts which are gone were discarded, the first one first.
     *
     * @param  Collection<int, EstimateInvoicing>  $gone
     * @return Collection<int, Collection<int, HistoryEntry>> by the draft's id
     */
    private static function discards(Collection $gone): Collection
    {
        return $gone->isEmpty() ? new Collection : HistoryEntry::query()
            ->where('subject_type', Action::SUBJECT_INVOICE_DRAFT)->whereIn('subject_id', $gone->pluck('invoice_draft_id')->unique()->values()->all())
            ->where('action', Action::INVOICE_DRAFT_DISCARDED)->orderBy('id')->get()->groupBy('subject_id');
    }

    private static function day(\DateTimeInterface $moment): string
    {
        return Clock::local($moment)->toDateString();
    }
}
