<?php

namespace App\Estimates;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Recording the answer to an estimate (section P of the plan for 0.13): it was
 * accepted, declined or withdrawn, on a date, with a note if one is typed. It
 * posts nothing and tells nobody.
 *
 * An answer may be recorded over an earlier one, and after the offer ran out.
 * Each is a row that stays; the one recorded last counts, whatever its date.
 *
 * Refused, with every reason at once and nothing written: an answer that is
 * none of the three (answer_unknown), no date or one that is none
 * (date_required, date_invalid), a date before the estimate's
 * (answer_before_estimate), a note over its limit (too_long), and an estimate
 * that was replaced (estimate_replaced). The lock date is not asked, and a date
 * after today is taken as it is typed.
 *
 * record() is one database transaction (the caller's when one is open, which
 * must have read nothing before). It locks the estimate's row and no other, and
 * issuing an estimate that replaces it locks the same row: so an answer is
 * recorded before the replacement, or is refused after it. Only then are the
 * request key and the replacement read, plainly (App\Expenses\Receipts says
 * why not with a lock). The form sent twice, at the same moment too, gives the
 * first answer and writes nothing, even once the estimate is replaced.
 */
final class EstimateAnswers
{
    /** The most characters a note holds. */
    public const NOTE_LIMIT = 500;

    /**
     * Record an answer, or return the one this form already recorded.
     *
     * @param  array{answer?: mixed, date?: mixed, note?: mixed}  $fields  the date as 'YYYY-MM-DD'
     *
     * @throws Refused nothing was written
     */
    public function record(Estimate|int $estimate, array $fields, string $requestKey): EstimateAnswer
    {
        RequestKeys::require($requestKey);
        $id = $estimate instanceof Estimate ? $estimate->id : $estimate;
        [$answer, $date, $note] = array_map(SettlementForms::text(...), [$fields['answer'] ?? null, $fields['date'] ?? null, $fields['note'] ?? null]);

        try {
            return DB::transaction(static function () use ($id, $answer, $date, $note, $requestKey): EstimateAnswer {
                $estimate = Estimate::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $first = self::byRequestKey($requestKey, $id);

                if ($first !== null) {
                    return $first;
                }

                $refusals = self::refusals($estimate, $answer, $date, $note);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                $row = EstimateAnswer::query()->create([
                    'estimate_id' => $id, 'answer' => $answer, 'answer_date' => $date, 'note' => $note,
                    'request_key' => $requestKey, 'recorded_at' => Clock::utc(), 'recorded_by' => auth()->id(),
                ]);

                History::record(Action::ESTIMATE_ANSWERED, Action::SUBJECT_ESTIMATE, $id, null, [
                    'number' => $estimate->number, 'answer_id' => $row->id, 'answer' => $answer, 'answer_date' => $date, 'note' => $note,
                ]);

                return $row;
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same form at the same moment: the other request's answer is the answer. Nothing of this one was written.
            return self::byRequestKey($requestKey, $id) ?? throw $collision;
        }
    }

    /** @return list<Refusal> */
    private static function refusals(Estimate $estimate, ?string $answer, ?string $date, ?string $note): array
    {
        $refusals = [];
        $replacement = $estimate->replacedBy()->first();
        $issued = Dates::plain((string) $estimate->estimate_date);

        if ($replacement !== null) {
            $refusals[] = Refusal::of(Reasons::ESTIMATE_REPLACED, "{$estimate->number} was replaced by {$replacement->number}, so it takes no answer. Record the answer on {$replacement->number}.");
        }

        if (! in_array($answer, EstimateAnswer::ANSWERS, true)) {
            $refusals[] = Refusal::of(Reasons::ANSWER_UNKNOWN);
        }

        if ($date === null) {
            $refusals[] = Refusal::of(Reasons::DATE_REQUIRED, 'The answer needs a date.');
        } elseif (! Dates::isDate($date)) {
            $refusals[] = Refusal::of(Reasons::DATE_INVALID);
        } elseif ($date < $issued) {
            $refusals[] = Refusal::of(Reasons::ANSWER_BEFORE_ESTIMATE, sprintf('The answer\'s date, %s, is before the date of %s, %s.', Dates::words($date), $estimate->number, Dates::words($issued)));
        }

        if ($note !== null && mb_strlen($note) > self::NOTE_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The note is at most '.self::NOTE_LIMIT.' characters.');
        }

        return $refusals;
    }

    private static function byRequestKey(string $requestKey, int $estimateId): ?EstimateAnswer
    {
        $found = EstimateAnswer::query()->where('request_key', $requestKey)->first();

        if ($found !== null && $found->estimate_id !== $estimateId) {
            throw new InvalidArgumentException('That request key was used for an answer to another estimate.');
        }

        return $found;
    }
}
