<?php

namespace App\Recurring;

use App\Invoicing\DocumentVoids;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

        $stands = $this->stand(new Collection(array_merge(...array_map(array_values(...), array_values($last)))));

        return array_map(static fn (array $dates): array => array_map(static fn (ScheduleOccurrence $row): array => ['occurrence' => $row, 'stands' => $stands[$row->id]], $dates), $last);
    }

    /**
     * Whether each of these answers stands. Of one date only the last can: the
     * next attempt is written once the one before has fallen, and what has
     * fallen does not stand again.
     *
     * @param  Collection<int, ScheduleOccurrence>  $rows
     * @return array<int, bool> by the answers' ids
     */
    public function stand(Collection $rows): array
    {
        $fallen = $this->fallen($rows);

        return $rows->mapWithKeys(static fn (ScheduleOccurrence $row): array => [$row->id => ! isset($fallen[$row->id])])->all();
    }

    /**
     * The answer that names a document, if one does: a document made from a
     * schedule, or linked to one, says so. A bill and an expense are named
     * themselves; an invoice and a journal entry by the draft they came from.
     * Whether the answer stands is not asked here.
     *
     * Inside a transaction it is a shared lock and not a plain read, which on
     * MySQL would hide what others write while the caller's locks are waited for.
     */
    public function naming(VendorBill|Expense|InvoiceDraft|JournalDraft|Invoice|LedgerEntry $document): ?ScheduleOccurrence
    {
        $document = match (true) {
            $document instanceof Invoice => InvoiceDraft::query()->where('issued_invoice_id', $document->id)->first(),
            $document instanceof LedgerEntry => $document->source_type === JournalDrafts::SOURCE_TYPE ? JournalDraft::query()->find($document->source_id) : null,
            default => $document,
        };

        if ($document === null) {
            return null;
        }

        $row = $this->namingRow(match (true) {
            $document instanceof VendorBill => VendorBill::DOCUMENT_TYPE,
            $document instanceof Expense => Expense::DOCUMENT_TYPE,
            $document instanceof InvoiceDraft => ScheduleOccurrence::INVOICE_DRAFT,
            default => JournalDrafts::SOURCE_TYPE,
        }, $document->id);

        // The row of a draft that was discarded, whose id this draft was given.
        return $row !== null && self::isLaterThan($document, $row) ? null : $row;
    }

    /** naming(), by the type an answer gives a bill or an expense and its id. */
    public function namingRow(string $type, int $id): ?ScheduleOccurrence
    {
        return ScheduleOccurrence::query()->where('document_type', $type)->where('document_id', $id)
            ->when(DB::transactionLevel() > 0, static fn (Builder $query) => $query->sharedLock())
            ->orderByDesc('id')->first();
    }

    /** Whether a draft was made after the answer was recorded, so that it is another with the same id. */
    public static function isLaterThan(Model $document, ScheduleOccurrence $row): bool
    {
        return ($document instanceof InvoiceDraft || $document instanceof JournalDraft) && $document->created_at?->greaterThan($row->recorded_at) === true;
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

                if ($document === null || ($document !== true && self::isLaterThan($document, $row))) {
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
