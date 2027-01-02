<?php

namespace App\Recurring;

use App\History\Action;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Ledger\FaultPlace;
use App\Ledger\LedgerFault;
use App\Models\Expense;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use Illuminate\Support\Facades\DB;

/**
 * The schedules' part of `php artisan anvil:documents:check` (the recurring
 * documents plan's section N): the answers to schedules' dates against the
 * documents they name.
 *
 *  - an answer names what it can: a skip nothing, a link an expense of a bill's
 *    or an expense's schedule, and what was made the kind of document its
 *    schedule makes (answer_differs);
 *  - the document an answer names is there; a draft that is not there was
 *    discarded, which the history says (document_missing);
 *  - a date's attempts are 1, 2, 3 and so on, and only the last one stands, so a
 *    date is not answered twice over (attempts_differ);
 *  - no document answers two dates: no two answers that stand name the same one
 *    (answered_twice).
 *
 * What a schedule says may be changed at any time, and what is made may be typed
 * over. So it is not asked whether an answer's date is still one of the
 * schedule's, or whether a document has the schedule's contact, amount or
 * accounts: that they differ is no fault.
 *
 * With no schedule there is nothing to check (covers() is false). It only reads.
 */
final class SchedulesCheck
{
    public const ANSWER_DIFFERS = 'answer_differs';

    public const DOCUMENT_MISSING = 'document_missing';

    public const ATTEMPTS_DIFFER = 'attempts_differ';

    public const ANSWERED_TWICE = 'answered_twice';

    /** What an answer may name: its table, what it is called, and the history's subject and action of a draft that was discarded. */
    private const DOCUMENTS = [
        VendorBill::DOCUMENT_TYPE => ['table' => 'vendor_bills', 'label' => 'Bill', 'discarded' => null],
        Expense::DOCUMENT_TYPE => ['table' => 'expenses', 'label' => 'Expense', 'discarded' => null],
        ScheduleOccurrence::INVOICE_DRAFT => ['table' => 'invoice_drafts', 'label' => 'Invoice draft', 'discarded' => [Action::SUBJECT_INVOICE_DRAFT, Action::INVOICE_DRAFT_DISCARDED]],
        JournalDrafts::SOURCE_TYPE => ['table' => 'journal_drafts', 'label' => 'Journal draft', 'discarded' => [Action::SUBJECT_DRAFT, Action::DRAFT_DISCARDED]],
    ];

    private int $schedules = 0;

    private int $count = 0;

    public function __construct(private readonly Answers $answers) {}

    /** @return list<LedgerFault> every fault found; none when the answers are whole, or there is no schedule */
    public function run(): array
    {
        $schedules = DB::table('schedules')->get(['id', 'name', 'kind'])->keyBy('id');
        $this->schedules = $schedules->count();
        $rows = ScheduleOccurrence::query()->orderBy('schedule_id')->orderBy('due_date')->orderBy('attempt')->get();
        $this->count = $rows->count();

        if ($this->schedules === 0) {
            return [];
        }

        $faults = [];
        $stands = $this->answers->stand($rows);
        $there = self::there();
        $named = [];
        $answers = [];
        $dates = [];

        foreach ($rows as $row) {
            $schedule = $schedules->get($row->schedule_id);
            $due = Dates::plain((string) $row->due_date);
            $what = sprintf('%s of %s, attempt %d', $due, $schedule->name ?? "schedule {$row->schedule_id}", $row->attempt);
            $about = new FaultPlace('schedule', $row->schedule_id, $schedule?->name, date: $due);
            $dates["{$row->schedule_id}|{$due}"][] = [$row, $what, $about];

            if ($schedule === null || ! self::namesWhatItCan($row, $schedule->kind)) {
                $faults[] = new LedgerFault(self::ANSWER_DIFFERS, sprintf('%s is answered "%s" and names %s, which does not go together.', $what, $row->answer, $row->document_type ?? 'no document'), $about);

                continue;
            }

            if ($row->document_type === null) {
                continue;
            }

            $label = self::DOCUMENTS[$row->document_type]['label']." {$row->document_id}";

            if (! isset($there[$row->document_type][$row->document_id])) {
                $faults[] = new LedgerFault(self::DOCUMENT_MISSING, self::DOCUMENTS[$row->document_type]['discarded'] === null
                    ? "{$what} names {$label}, which is not there."
                    : "{$what} names {$label}, which is not there, and the history does not say that it was discarded.", $about);
            } elseif ($stands[$row->id]) {
                $named[$label][] = $what;
                $answers[$label] = new FaultPlace($row->document_type, $row->document_id, $label);
            }
        }

        foreach ($dates as $attempts) {
            foreach ($attempts as $index => [$row, $what, $about]) {
                if ($row->attempt !== $index + 1) {
                    $faults[] = new LedgerFault(self::ATTEMPTS_DIFFER, "{$what} is not the next one: the attempts of a date are counted from 1 with none left out.", $about);

                    break;
                }

                if ($stands[$row->id] && $index < count($attempts) - 1) {
                    $faults[] = new LedgerFault(self::ATTEMPTS_DIFFER, "{$what} still stands, and there is an answer after it.", $about);
                }
            }
        }

        foreach ($named as $label => $dated) {
            if (count($dated) > 1) {
                $faults[] = new LedgerFault(self::ANSWERED_TWICE, sprintf('%s answers more than one date: %s.', $label, implode('; ', $dated)), $answers[$label]);
            }
        }

        return $faults;
    }

    /** Whether the last run had anything to check: a schedule. */
    public function covers(): bool
    {
        return $this->schedules > 0;
    }

    /** How many answers the last run checked. */
    public function count(): int
    {
        return $this->count;
    }

    /** How many schedules there are, retired ones included. */
    public function schedules(): int
    {
        return $this->schedules;
    }

    private static function namesWhatItCan(ScheduleOccurrence $row, string $kind): bool
    {
        return match ($row->answer) {
            ScheduleOccurrence::SKIPPED => $row->document_type === null && $row->document_id === null,
            ScheduleOccurrence::LINKED => $row->document_type === Expense::DOCUMENT_TYPE && $row->document_id !== null && in_array($kind, [Schedule::KIND_BILL, Schedule::KIND_EXPENSE], true),
            ScheduleOccurrence::MADE => in_array($kind, Schedule::KINDS, true) && $row->document_type === ScheduleDocuments::typeOf($kind) && $row->document_id !== null,
            default => false,
        };
    }

    /** @return array<string, array<int, true>> document type => the ids an answer names that are there, or were discarded as a draft may be */
    private static function there(): array
    {
        $there = [];

        foreach (self::DOCUMENTS as $type => $of) {
            $named = static fn () => DB::table('schedule_occurrences')->where('document_type', $type)->select('document_id');
            $ids = DB::table($of['table'])->whereIn('id', $named())->pluck('id')->all();

            if ($of['discarded'] !== null) {
                array_push($ids, ...DB::table('activity_history')->where('subject_type', $of['discarded'][0])->where('action', $of['discarded'][1])->whereIn('subject_id', $named())->pluck('subject_id')->all());
            }

            $there[$type] = array_fill_keys(array_map(intval(...), $ids), true);
        }

        return $there;
    }
}
