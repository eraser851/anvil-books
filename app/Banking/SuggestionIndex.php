<?php

namespace App\Banking;

/**
 * One side's lines, found by amount and day without going through them all, for
 * BankSuggestions. A line is named by its place in the list it was given,
 * which is in date order.
 */
final readonly class SuggestionIndex
{
    /** @var array<string, list<int>> by amount; by amount and check number; and by amount, those with no number */
    private array $places;

    /** @var array{in: list<int>, out: list<int>} */
    private array $ways;

    /** @param  list<SuggestionRow>  $rows  in date order */
    public function __construct(private array $rows)
    {
        $places = [];
        $ways = ['in' => [], 'out' => []];

        foreach ($rows as $place => $row) {
            $places["any|{$row->amount}"][] = $place;
            $places[$row->number === null ? "none|{$row->amount}" : "{$row->number}|{$row->amount}"][] = $place;
            $ways[$row->amount > 0 ? 'in' : 'out'][] = $place;
        }

        $this->places = $places;
        $this->ways = $ways;
    }

    /**
     * The lines of the same amount that may be the line: within 7 days, or with the same check number within 180; never
     * one with another number.
     *
     * @return list<int> in date order, at most $limit
     */
    public function agreeing(SuggestionRow $line, int $limit): array
    {
        if ($line->number === null) {
            return $this->within($this->places["any|{$line->amount}"] ?? [], $line->day, BankSuggestions::DAYS, $limit);
        }

        $agree = [
            ...$this->within($this->places["{$line->number}|{$line->amount}"] ?? [], $line->day, BankSuggestions::CHECK_DAYS, $limit),
            ...$this->within($this->places["none|{$line->amount}"] ?? [], $line->day, BankSuggestions::DAYS, $limit),
        ];
        sort($agree);

        return array_slice($agree, 0, $limit);
    }

    /**
     * The lines a group for the line may be made of: the same way, smaller, within the days, and with no other check number.
     *
     * @param  int  $limit  the most that are tried
     * @param  int  $window  the most that are looked over
     * @return list<int>|null in date order; null when there are too many
     */
    public function near(SuggestionRow $line, int $days, int $limit, int $window): ?array
    {
        $near = [];
        $within = $this->within($this->ways[$line->amount > 0 ? 'in' : 'out'], $line->day, $days, $window + 1);

        if (count($within) > $window) {
            return null;
        }

        foreach ($within as $place) {
            $row = $this->rows[$place];

            if (abs($row->amount) < abs($line->amount) && ($row->number === null || $line->number === null || $row->number === $line->number)) {
                $near[] = $place;
            }

            if (count($near) > $limit) {
                return null;
            }
        }

        return $near;
    }

    /**
     * @param  list<int>  $places  in date order
     * @return list<int> those within the days either way, at most $limit
     */
    private function within(array $places, int $day, int $days, int $limit): array
    {
        [$low, $high] = [0, count($places)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($this->rows[$places[$middle]]->day < $day - $days) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        $found = [];

        for ($count = count($places); $low < $count && count($found) < $limit && $this->rows[$places[$low]]->day <= $day + $days; $low++) {
            $found[] = $places[$low];
        }

        return $found;
    }
}
