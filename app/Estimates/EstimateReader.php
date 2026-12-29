<?php

namespace App\Estimates;

use Anvil\Core\Clock;
use App\Ledger\Dates;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateLine;

/**
 * What estimates read (section P of the plan for 0.13): one word each, worked
 * out from the rows and never stored. The first of these that applies:
 *
 *  1. replaced, once the estimate that names it is issued (a draft that is to
 *     replace it changes nothing);
 *  2. the answer recorded last: accepted, declined or withdrawn;
 *  3. out of date, from the day after its good-until date. With none, never;
 *  4. open.
 *
 * Beside the word, each line and where it went: the invoice drafts and invoices
 * it is on, from which what is invoiced and what is left are added up
 * (LinePlaces, EstimateReading).
 *
 * now() reads everything recorded so far. on() reads a day as it stood at its
 * end: the answers recorded, the replacements issued, and the lines copied,
 * discarded, invoiced and voided by then, on the install's clock. An answer's
 * own date is not asked in either. It only reads.
 */
final class EstimateReader
{
    /** How many estimates one query asks for. */
    private const AT_ONCE = 500;

    public function __construct(private readonly LinePlaces $places) {}

    /** What an estimate reads now. */
    public function of(Estimate $estimate): EstimateReading
    {
        return $this->now([$estimate])[$estimate->id];
    }

    /**
     * What estimates read now, today being the install's.
     *
     * @param  iterable<Estimate>  $estimates
     * @return array<int, EstimateReading> by the estimate's id, in the order given
     */
    public function now(iterable $estimates): array
    {
        return $this->read($estimates, Clock::date(), static fn (): bool => true, null);
    }

    /**
     * What estimates read at the end of a day. One issued after that day is
     * left out: it was not there yet.
     *
     * @param  iterable<Estimate>  $estimates
     * @return array<int, EstimateReading> by the estimate's id, in the order given
     */
    public function on(string $day, iterable $estimates): array
    {
        Dates::require($day);
        $byThen = static fn (Estimate|EstimateAnswer $row): bool => Clock::local($row instanceof Estimate ? $row->issued_at : $row->recorded_at)->toDateString() <= $day;

        return $this->read(collect($estimates)->filter($byThen), $day, $byThen, $day);
    }

    /**
     * @param  iterable<Estimate>  $estimates
     * @param  callable(Estimate|EstimateAnswer): bool  $counts  whether an answer, or the estimate that replaces one, was there
     * @param  string|null  $asOf  the day whose end the lines are read at; null for now
     * @return array<int, EstimateReading>
     */
    private function read(iterable $estimates, string $day, callable $counts, ?string $asOf): array
    {
        $readings = [];

        foreach (collect($estimates)->chunk(self::AT_ONCE) as $some) {
            $ids = $some->map(static fn (Estimate $estimate): int => $estimate->id)->values()->all();
            $replacedBy = Estimate::query()->whereIn('replaces_estimate_id', $ids)->orderBy('id')->get()->filter($counts)->keyBy('replaces_estimate_id');
            // In the order they were recorded, so the last one of each estimate is what keyBy() keeps.
            $answers = EstimateAnswer::query()->whereIn('estimate_id', $ids)->orderBy('id')->get()->filter($counts)->keyBy('estimate_id');
            $lines = EstimateLine::query()->whereIn('estimate_id', $ids)->orderBy('line_no')->get()->groupBy('estimate_id');
            $places = $this->places->of($ids, $asOf);

            foreach ($some as $estimate) {
                $replacement = $replacedBy->get($estimate->id);
                $answer = $answers->get($estimate->id);
                $readings[$estimate->id] = new EstimateReading(
                    $estimate,
                    self::state($estimate, $day, $replacement, $answer),
                    $replacement,
                    $answer,
                    array_map(static fn (EstimateLine $line): EstimateLineReading => self::line($line, $places[$line->id] ?? []), $lines->get($estimate->id)?->all() ?? []),
                );
            }
        }

        return $readings;
    }

    /** @param list<LinePlace> $places */
    private static function line(EstimateLine $line, array $places): EstimateLineReading
    {
        return new EstimateLineReading(
            $line,
            array_values(array_filter($places, static fn (LinePlace $place): bool => $place->stands())),
            array_values(array_filter($places, static fn (LinePlace $place): bool => ! $place->stands())),
        );
    }

    private static function state(Estimate $estimate, string $day, ?Estimate $replacement, ?EstimateAnswer $answer): EstimateState
    {
        return match (true) {
            $replacement !== null => EstimateState::Replaced,
            $answer !== null => EstimateState::from($answer->answer),
            $estimate->good_until !== null && Dates::plain((string) $estimate->good_until) < $day => EstimateState::OutOfDate,
            default => EstimateState::Open,
        };
    }
}
