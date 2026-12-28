<?php

namespace App\Recurring;

use App\Invoicing\DocumentVoids;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use Illuminate\Support\Collection;

/**
 * The answers to schedules' dates, read: the last answer of each date, and
 * whether it stands (the recurring documents plan's section N). A date whose
 * last answer stands is not due; one whose last answer has fallen is due again,
 * as the next attempt.
 *
 * An answer stands:
 *  - skipped: always, a skip is final;
 *  - a bill or an expense, made or linked: while it is not void;
 *  - an invoice's draft: while the draft is there, and the invoice it became,
 *    once issued, is not void;
 *  - a journal entry's draft: while the draft is there, posted or not. An entry
 *    is reversed, not voided, and reversing it leaves the date answered.
 *
 * A discarded draft is deleted, and after a restore its id may be given to
 * another draft. So a draft counts as the one an answer names only when it was
 * there when the answer was recorded: a writer makes the draft first.
 */
final class Answers
{
    /**
     * The last answer of each date of these schedules.
     *
     * @param  list<int>  $scheduleIds
     * @return array<int, array<string, array{occurrence: ScheduleOccurrence, stands: bool}>> schedule id => due date => its last answer
     */
    public function last(array $scheduleIds): array
    {
        $last = [];

        foreach (ScheduleOccurrence::query()->whereIn('schedule_id', $scheduleIds)->orderBy('attempt')->get() as $row) {
            $last[$row->schedule_id][Dates::plain((string) $row->due_date)] = $row;
        }

        $fallen = $this->fallen(new Collection(array_merge(...array_map(array_values(...), array_values($last)))));

        return array_map(static fn (array $dates): array => array_map(static fn (ScheduleOccurrence $row): array => ['occurrence' => $row, 'stands' => ! isset($fallen[$row->id])], $dates), $last);
    }

    /**
     * @param  Collection<int, ScheduleOccurrence>  $rows
     * @return array<int, true> the ids of the answers that no longer stand
     */
    private function fallen(Collection $rows): array
    {
        $fallen = [];

        foreach ($rows->whereNotNull('document_type')->groupBy('document_type') as $type => $of) {
            $ids = $of->pluck('document_id')->unique()->values()->all();
            $stands = match ($type) {
                VendorBill::DOCUMENT_TYPE, Expense::DOCUMENT_TYPE => $this->standingDocuments($type, $ids),
                ScheduleOccurrence::INVOICE_DRAFT => $this->standingInvoiceDrafts($ids),
                JournalDrafts::SOURCE_TYPE => JournalDraft::query()->whereIn('id', $ids)->get()->keyBy('id')->all(),
                default => [],
            };

            foreach ($of as $row) {
                $document = $stands[$row->document_id] ?? null;

                if ($document === null || ($document !== true && $document->created_at?->greaterThan($row->recorded_at))) {
                    $fallen[$row->id] = true;
                }
            }
        }

        return $fallen;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function standingDocuments(string $type, array $ids): array
    {
        return array_diff_key(array_fill_keys($ids, true), array_flip(self::void($type, $ids)));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, InvoiceDraft>
     */
    private function standingInvoiceDrafts(array $ids): array
    {
        $drafts = InvoiceDraft::query()->whereIn('id', $ids)->get()->keyBy('id');
        $void = self::void(DocumentVoids::INVOICE, array_values($drafts->pluck('issued_invoice_id')->filter()->all()));

        return $drafts->reject(static fn (InvoiceDraft $draft): bool => in_array($draft->issued_invoice_id, $void, true))->all();
    }

    /**
     * @param  list<int>  $ids
     * @return list<int> those of them that are void
     */
    private static function void(string $type, array $ids): array
    {
        return array_values(DocumentVoid::query()->where('document_type', $type)->whereIn('document_id', $ids)->pluck('document_id')->all());
    }
}
