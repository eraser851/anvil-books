<?php

namespace Anvil\Platform\Statements\Csv;

use Anvil\Core\Currency;
use Anvil\Platform\Statements\StatementAmount;

/**
 * The rows of a CSV file with its headings found: the lines above them (an
 * account's name, a period) set apart, and the rows below.
 *
 * @internal
 */
final readonly class CsvSheet
{
    /** A row wider than this has no columns anyone could choose from. */
    private const MOST_COLUMNS = 200;

    /** How many rows the headings may stand below. */
    private const HEADINGS_WITHIN = 40;

    /**
     * @param  list<string>  $headings
     * @param  array<int, list<string>>  $rows  below the headings, by the file's line number
     */
    private function __construct(
        public array $headings,
        public ?int $headingLine,
        public int $linesAbove,
        public array $rows,
    ) {}

    /** @param  array<int, list<string>>  $rows  as CsvSplitter gives them, one at least */
    public static function of(array $rows, Currency $currency): ?self
    {
        $widths = array_count_values(array_map(static fn (array $cells): int => count(self::trimmed($cells)), $rows));
        arsort($widths);
        $width = (int) array_key_first($widths);

        [$headingLine, $first] = self::headings(array_slice($rows, 0, self::HEADINGS_WITHIN, true), $width, $currency);

        if ($first === null) {
            return null;
        }

        $above = count(array_filter(array_keys($rows), static fn (int $line): bool => $line < $first));
        $below = array_slice($rows, $above + ($headingLine === null ? 0 : 1), null, true);
        $named = $headingLine === null ? [] : self::trimmed($rows[$headingLine]);
        // With no headings to go by, every cell of the widest row has a column.
        $columns = $headingLine === null
            ? max(array_map(static fn (array $cells): int => count(self::trimmed($cells)), $below))
            : max(count($named), $width);

        return $columns < 2 || $columns > self::MOST_COLUMNS ? null : new self(self::names($named, $columns), $headingLine, $above, $below);
    }

    /**
     * One column's cells, a cell for each row.
     *
     * @return array<int, string> by the file's line number
     */
    public function column(string $heading): array
    {
        $index = (int) array_search($heading, $this->headings, true);

        return array_map(static fn (array $cells): string => $cells[$index] ?? '', $this->rows);
    }

    /**
     * The cells without the empty ones at the end.
     *
     * @param  list<string>  $cells
     * @return list<string>
     */
    public static function trimmed(array $cells): array
    {
        while ($cells !== [] && $cells[count($cells) - 1] === '') {
            array_pop($cells);
        }

        return $cells;
    }

    /**
     * The line with the headings, and the first line that is not above the
     * table. A row that names a date column and another known one is the
     * headings; failing that, the first row about as wide as the rest, unless a
     * row with a date and an amount in it comes first: then there are none.
     *
     * @param  array<int, list<string>>  $rows
     * @return array{0: int|null, 1: int|null}
     */
    private static function headings(array $rows, int $width, Currency $currency): array
    {
        $wide = null;

        foreach ($rows as $line => $cells) {
            if (self::looksLikeALine($cells, $currency)) {
                return $wide === null ? [null, $line] : [$wide, $wide];
            }

            if (CsvGuesser::namesColumns($cells)) {
                return [$line, $line];
            }

            if ($wide === null && count(self::trimmed($cells)) >= max(2, $width - 1)) {
                $wide = $line;
            }
        }

        return [$wide, $wide];
    }

    /** @param  list<string>  $cells */
    private static function looksLikeALine(array $cells, Currency $currency): bool
    {
        $dates = 0;
        $amounts = 0;

        foreach (array_slice($cells, 0, self::MOST_COLUMNS) as $cell) {
            if ($cell === '') {
                continue;
            }

            if (DateFormat::anyReads($cell)) {
                $dates++;
            } elseif (StatementAmount::isAmount($cell, $currency)) {
                $amounts++;
            }
        }

        return $dates > 0 && $amounts > 0;
    }

    /**
     * A name for every column: its heading, or "Column 3" when it has none; a
     * heading used twice gets "(2)" after it the second time.
     *
     * @param  list<string>  $named
     * @return list<string>
     */
    private static function names(array $named, int $columns): array
    {
        $names = [];

        for ($i = 0; $i < $columns; $i++) {
            $name = ($named[$i] ?? '') === '' ? 'Column '.($i + 1) : $named[$i];
            $unique = $name;

            for ($n = 2; in_array($unique, $names, true); $n++) {
                $unique = "{$name} ({$n})";
            }

            $names[] = $unique;
        }

        return $names;
    }
}
