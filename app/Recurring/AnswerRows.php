<?php

namespace App\Recurring;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;

/**
 * Writes the answer to a schedule's date: the row, and one history line on the
 * schedule. For DueDates and CopyAnswers only, in their transaction, once the
 * schedule's row is held and the document the answer names is written.
 */
final class AnswerRows
{
    public static function write(Schedule $schedule, string $dueDate, int $attempt, string $answer, ?string $type = null, ?int $documentId = null, ?string $reason = null): ScheduleOccurrence
    {
        $said = [
            'due_date' => $dueDate,
            'attempt' => $attempt,
            'answer' => $answer,
            'document_type' => $type,
            'document_id' => $documentId,
            'reason' => $reason,
        ];
        $row = ScheduleOccurrence::query()->create(['schedule_id' => $schedule->id] + $said + [
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        History::record(Action::SCHEDULE_DATE_ANSWERED, Action::SUBJECT_SCHEDULE, $schedule->id, null, $said);

        return $row;
    }
}
