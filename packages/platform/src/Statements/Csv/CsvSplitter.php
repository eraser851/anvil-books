<?php

namespace Anvil\Platform\Statements\Csv;

use Anvil\Platform\Statements\StatementRefusal;
use Anvil\Platform\Statements\StatementRefused;

/**
 * Splits separated text into rows of cells, the way banks and spreadsheets
 * write it:
 * - commas, semicolons, tabs or vertical bars between the cells, whichever
 *   splits the most rows into the same number of them;
 * - quoted cells, with "" for a quote inside, and separators and line breaks
 *   inside quotes; a quote in the middle of a cell is kept as written;
 * - a spreadsheet's ="00123" is read as 00123; blank space round a cell goes.
 *
 * A row has the number of the file's line it begins on, blank lines counted.
 * Blank rows are left out.
 *
 * @internal
 */
final class CsvSplitter
{
    private const DELIMITERS = [',', ';', "\t", '|'];

    /** How much of the file the separator is judged by. */
    private const SAMPLE_BYTES = 65536;

    private const SAMPLE_ROWS = 60;

    /** More cells than this in one file are no statement, and are not held in memory. */
    private const MOST_CELLS = 1000000;

    /** The separator, for a text in UTF-8 with LF line ends. */
    public static function delimiter(string $text): string
    {
        $sample = implode("\n", array_slice(explode("\n", substr($text, 0, self::SAMPLE_BYTES)), 0, self::SAMPLE_ROWS));
        $best = ',';
        $bestScore = [0, 0];

        foreach (self::DELIMITERS as $candidate) {
            [$rows] = self::rows($sample, $candidate, PHP_INT_MAX);
            $widths = array_count_values(array_map(count(...), $rows));

            // The most rows of one width, one more cell allowed for rows that end with a separator; the wider wins a tie.
            foreach ($widths as $width => $count) {
                $score = [$count + ($widths[$width + 1] ?? 0), $width];

                if ($width >= 2 && $score > $bestScore) {
                    [$best, $bestScore] = [$candidate, $score];
                }
            }
        }

        return $best;
    }

    /**
     * @param  int  $most  stop after this many rows
     * @return array{0: array<int, list<string>>, 1: bool} the rows by line number, and whether there were more
     *
     * @throws StatementRefused QUOTE_NOT_CLOSED or TOO_COMPLEX
     */
    public static function split(string $text, string $delimiter, int $most): array
    {
        [$rows, $more, $openQuote] = self::rows($text, $delimiter, $most);

        if ($openQuote !== null) {
            throw StatementRefused::because(StatementRefusal::QUOTE_NOT_CLOSED, $openQuote);
        }

        return [$rows, $more];
    }

    /** @return array{0: array<int, list<string>>, 1: bool, 2: int|null} the rows, whether there were more, and the line of a quote left open */
    private static function rows(string $text, string $delimiter, int $most): array
    {
        $rows = [];
        $cells = [];
        $holdsSomething = false;
        $count = 0;
        $line = 1;
        $rowLine = 1;
        $at = 0;
        $length = strlen($text);
        $stops = $delimiter."\n";

        while ($at < $length || $cells !== []) {
            // One cell, from here to the separator or the end of the line.
            $begins = $at + strspn($text, ' ', $at);
            $cell = '';

            if (($text[$begins] ?? '') === '"') {
                $at = $begins + 1;

                while (true) {
                    $quote = strpos($text, '"', $at);

                    if ($quote === false) {
                        return [$rows, false, $line];
                    }

                    $cell .= substr($text, $at, $quote - $at);
                    $at = $quote + 1;

                    if (($text[$at] ?? '') !== '"') {
                        break;
                    }

                    $cell .= '"';
                    $at++;
                }

                $line += substr_count($cell, "\n");
            }

            $rest = strcspn($text, $stops, $at);
            $cell = self::clean($cell.substr($text, $at, $rest));
            $at += $rest;
            $cells[] = $cell;
            $holdsSomething = $holdsSomething || $cell !== '';

            if (++$count > self::MOST_CELLS) {
                throw StatementRefused::because(StatementRefusal::TOO_COMPLEX);
            }

            if (($text[$at] ?? '') === $delimiter) {
                $at++;

                // A separator at the very end of the text still has an empty cell after it.
                continue;
            }

            if ($holdsSomething) {
                if (count($rows) >= $most) {
                    return [$rows, true, null];
                }

                $rows[$rowLine] = $cells;
            }

            $at++;
            $rowLine = ++$line;
            $cells = [];
            $holdsSomething = false;
        }

        return [$rows, false, null];
    }

    private static function clean(string $cell): string
    {
        $cell = trim($cell);

        if (str_starts_with($cell, '=')) {
            if (str_starts_with($cell, '="') && str_ends_with($cell, '"') && strlen($cell) > 2) {
                return trim(substr($cell, 2, -1));
            }

            // What is left of ="00123" once the quotes were read as a cell's own.
            if (preg_match('/^=(\d{1,40})$/D', $cell, $match) === 1) {
                return $match[1];
            }
        }

        return $cell;
    }
}
