<?php

namespace App\Csv;

/**
 * Reads a CSV file into rows of cells, as spreadsheets and other programs
 * write them (the conventions Anvil Keep's import already keeps):
 * - UTF-8 with or without a byte-order mark, UTF-16 with a mark, or
 *   Windows-1252 when the bytes are not UTF-8;
 * - commas, semicolons, tabs or vertical bars between cells, whichever splits
 *   the most rows into the same number of cells;
 * - quoted cells, with "" for a quote inside, and separators and line breaks
 *   inside quotes;
 * - CR LF, LF or CR line ends; spaces around a cell trimmed;
 * - a spreadsheet's ="00123" read as 00123, and the apostrophe CsvWriter puts
 *   before a cell that would start a formula taken off again.
 *
 * Rows are numbered from 1, blank rows counted, so a row's number is the one a
 * spreadsheet shows. It reads only; what a column means is the caller's.
 */
final class CsvReader
{
    private const DELIMITERS = [',', ';', "\t", '|'];

    /**
     * The rows that hold something, by row number, each a list of trimmed cells.
     *
     * @return array<int, list<string>>
     *
     * @throws CsvException the file is empty or is not text
     */
    public function read(string $bytes): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $this->decode($bytes));

        if (trim($text) === '') {
            throw new CsvException('The file is empty.');
        }

        if (str_contains($text, "\0")) {
            throw new CsvException('The file is not a CSV file: it is not text.');
        }

        $delimiter = $this->delimiter($text);
        $rows = [];

        foreach ($this->records($text, $delimiter) as $number => $cells) {
            $cells = array_map(self::clean(...), $cells);

            if (implode('', $cells) !== '') {
                $rows[$number] = $cells;
            }
        }

        return $rows;
    }

    /** The text as UTF-8. */
    private function decode(string $bytes): string
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return substr($bytes, 3);
        }

        if (str_starts_with($bytes, "\xFF\xFE")) {
            return (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        }

        if (str_starts_with($bytes, "\xFE\xFF")) {
            return (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    /** The separator that splits the most rows into the same number (two or more) of cells. */
    private function delimiter(string $text): string
    {
        $sample = implode("\n", array_slice(explode("\n", $text), 0, 60));
        $best = ',';
        $bestScore = [0, 0];

        foreach (self::DELIMITERS as $candidate) {
            $widths = array_map('count', array_filter($this->records($sample, $candidate), static fn (array $cells): bool => implode('', $cells) !== ''));
            $score = [0, 0];

            foreach (array_unique($widths) as $width) {
                if ($width >= 2) {
                    $score = max($score, [count(array_filter($widths, static fn (int $w): bool => $w === $width)), $width]);
                }
            }

            if ($score > $bestScore) {
                [$best, $bestScore] = [$candidate, $score];
            }
        }

        return $best;
    }

    /**
     * @return array<int, list<string>> by row number, blank rows included
     */
    private function records(string $text, string $delimiter): array
    {
        $records = [];
        $cells = [];
        $cell = '';
        $quoted = false;
        $row = 1;
        $rowStart = 1;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($quoted) {
                if ($char === '"' && ($text[$i + 1] ?? '') === '"') {
                    $cell .= '"';
                    $i++;
                } elseif ($char === '"') {
                    $quoted = false;
                } else {
                    $cell .= $char;
                    $row += $char === "\n" ? 1 : 0;
                }

                continue;
            }

            if ($char === '"' && trim($cell) === '') {
                $quoted = true;
                $cell = '';
            } elseif ($char === $delimiter) {
                $cells[] = $cell;
                $cell = '';
            } elseif ($char === "\n") {
                $cells[] = $cell;
                $records[$rowStart] = $cells;
                $cells = [];
                $cell = '';
                $row++;
                $rowStart = $row;
            } else {
                $cell .= $char;
            }
        }

        if ($cell !== '' || $cells !== []) {
            $cells[] = $cell;
            $records[$rowStart] = $cells;
        }

        return $records;
    }

    private static function clean(string $cell): string
    {
        $cell = trim($cell);

        // A spreadsheet's way of keeping leading zeros: ="00123".
        if (preg_match('/^="(.*)"$/s', $cell, $match) === 1) {
            $cell = $match[1];
        }

        // CsvWriter's guard against formulas, taken off.
        if (strlen($cell) > 1 && $cell[0] === "'" && in_array($cell[1], CsvWriter::FORMULA_STARTS, true)) {
            $cell = substr($cell, 1);
        }

        return $cell;
    }
}
