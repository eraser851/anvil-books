<?php

namespace App\Recurring;

use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use Illuminate\Support\Collection;

/**
 * A schedule's past dates (the recurring documents plan's section L): each
 * date that was answered, with every answer it had and what each names now.
 * Made, void and made a second time, linked, or skipped with its reason.
 *
 * Every answer is shown, also for a date the schedule no longer has since it
 * was changed. A date that waits for its first answer is not here; it is
 * DueList's. The other way round, from a document to the schedule and the date
 * it answers, is Answers::naming().
 *
 * It only reads, for a page to show.
 */
final class ScheduleHistory
{
    public function __construct(private readonly Answers $answers) {}

    /** @return list<PastDate> in the order of the dates */
    public function of(Schedule $schedule): array
    {
        $rows = ScheduleOccurrence::query()->where('schedule_id', $schedule->id)->orderBy('due_date')->orderBy('attempt')->get();
        $byDate = [];

        foreach ($this->read($rows) as $answer) {
            $byDate[Dates::plain((string) $answer->occurrence->due_date)][] = $answer;
        }

        return array_map(static fn (string $date): PastDate => new PastDate($date, $byDate[$date]), array_keys($byDate));
    }

    /**
     * What each of these answers names now, in their order.
     *
     * @param  Collection<int, ScheduleOccurrence>  $rows
     * @return list<PastAnswer>
     */
    public function read(Collection $rows): array
    {
        $stands = $this->answers->stand($rows);
        $documents = [];

        foreach ($rows->whereNotNull('document_type')->groupBy('document_type') as $type => $of) {
            $ids = $of->pluck('document_id')->unique()->values()->all();
            $documents[$type] = match ($type) {
                VendorBill::DOCUMENT_TYPE => VendorBill::query()->whereIn('id', $ids)->get()->keyBy('id'),
                Expense::DOCUMENT_TYPE => Expense::query()->whereIn('id', $ids)->get()->keyBy('id'),
                ScheduleOccurrence::INVOICE_DRAFT => InvoiceDraft::query()->with('issuedInvoice')->whereIn('id', $ids)->get()->keyBy('id'),
                default => JournalDraft::query()->with('postedEntry')->whereIn('id', $ids)->get()->keyBy('id'),
            };
        }

        return array_values($rows->map(static function (ScheduleOccurrence $row) use ($stands, $documents): PastAnswer {
            $document = $row->document_type === null ? null : $documents[$row->document_type]->get($row->document_id);
            $document = $document === null || Answers::isLaterThan($document, $row) ? null : $document;

            return new PastAnswer($row, match (true) {
                $stands[$row->id] => PastAnswer::STANDS,
                $document === null => PastAnswer::DISCARDED,
                default => PastAnswer::VOID,
            }, $document, self::label($row, $document));
        })->all());
    }

    private static function label(ScheduleOccurrence $row, VendorBill|Expense|InvoiceDraft|JournalDraft|null $document): ?string
    {
        return match (true) {
            $document instanceof VendorBill, $document instanceof Expense => $document->label(),
            $document instanceof InvoiceDraft && $document->issuedInvoice !== null => $document->issuedInvoice->number,
            $document instanceof JournalDraft && $document->postedEntry !== null => $document->postedEntry->number,
            $row->document_type === ScheduleOccurrence::INVOICE_DRAFT => "Invoice draft {$row->document_id}",
            $row->document_type === JournalDrafts::SOURCE_TYPE => "Journal draft {$row->document_id}",
            default => null,
        };
    }
}
