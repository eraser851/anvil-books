<?php

namespace Anvil\Platform\Statements\Csv;

use Anvil\Core\Currency;
use Anvil\Platform\Statements\StatementAmount;

/**
 * Guesses which column of a CSV file holds what: by its heading, and by what
 * its cells hold where the headings do not say. Then the order of its dates and
 * its decimal mark, from every row.
 *
 * What could be taken two ways is not guessed. It is left out and asked.
 *
 * @internal
 */
final class CsvGuesser
{
    private const DATE = ['transaction date', 'trans date', 'trans. date', 'date', 'posted date', 'posting date', 'post date', 'date posted', 'transaction posted date', 'booking date', 'posted'];

    private const DESCRIPTION = ['description', 'payee', 'merchant', 'merchant name', 'name', 'details', 'transaction description', 'narrative', 'description 1', 'transaction', 'text'];

    private const MEMO = ['memo', 'notes', 'note', 'reference', 'extended description', 'additional info', 'description 2', 'details 2'];

    private const AMOUNT = ['amount', 'transaction amount', 'value', 'net amount'];

    private const OUT = ['debit', 'debits', 'withdrawal', 'withdrawals', 'money out', 'paid out', 'debit amount', 'charge', 'charges', 'outflow', 'amount debit'];

    private const IN = ['credit', 'credits', 'deposit', 'deposits', 'money in', 'paid in', 'credit amount', 'payment', 'payments', 'inflow', 'amount credit'];

    private const CHECK_NUMBER = ['check number', 'check no', 'check', 'check num', 'cheque number', 'cheque no', 'cheque'];

    private const BALANCE = ['balance', 'running balance', 'running bal', 'balance after', 'account balance', 'ending balance'];

    /** How many rows a column is judged by where its heading does not say. */
    private const SAMPLE_ROWS = 200;

    /** Whether a row names a column of dates and one more column that is known. */
    public static function namesColumns(array $cells): bool
    {
        return self::named($cells, self::DATE) !== null
            && self::named($cells, [...self::DESCRIPTION, ...self::AMOUNT, ...self::OUT, ...self::IN]) !== null;
    }

    /**
     * @return array{0: CsvAnswers, 1: list<string>, 2: list<DateFormat>, 3: string|null} the guess, what must be asked (CsvReading's constants), the date formats that fit, and a date that settles the order
     */
    public static function guess(CsvSheet $sheet, Currency $currency): array
    {
        $hasHeadings = $sheet->headingLine !== null;
        $headings = $sheet->headings;
        $find = static fn (array $names): ?string => $hasHeadings ? self::named($headings, $names) : null;
        $asks = [];

        [$date, $description, $amount, $out, $in] = [$find(self::DATE), $find(self::DESCRIPTION), $find(self::AMOUNT), $find(self::OUT), $find(self::IN)];

        // Money out and money in are a pair, and are taken before one amount column.
        [$amount, $out, $in] = $out !== null && $in !== null ? [null, $out, $in] : [$amount, null, null];
        $memo = $find(self::MEMO);
        $checkNumber = $find(self::CHECK_NUMBER);
        $balance = $find(self::BALANCE);

        if ($date === null || $description === null || ($amount === null && $out === null)) {
            $taken = array_filter([$date, $description, $amount, $out, $in, $memo, $checkNumber, $balance]);
            [$date, $description, $amount, $severalAmounts] = self::byContent($sheet, $currency, $taken, $date, $description, $amount, $out !== null);

            if ($severalAmounts) {
                $asks[] = CsvReading::AMOUNT_COLUMN;
            }
        }

        foreach ([CsvReading::DATE_COLUMN => $date, CsvReading::DESCRIPTION_COLUMN => $description, CsvReading::AMOUNT_COLUMN => $amount ?? $out] as $what => $column) {
            if ($column === null) {
                $asks[] = $what;
            }
        }

        $formats = [];
        $proof = null;

        if ($date !== null) {
            $dates = array_values(array_filter($sheet->column($date), static fn (string $cell): bool => $cell !== ''));
            $formats = DateFormat::fitting($dates);

            if (count($formats) > 1) {
                $asks[] = CsvReading::DATE_ORDER;
            } elseif ($formats !== []) {
                $proof = self::proof($dates, $formats[0]);
            }
        }

        $mark = '.';

        if ($amount !== null || $out !== null) {
            $cells = [];

            foreach (array_filter([$amount, $out, $in, $balance]) as $column) {
                array_push($cells, ...array_values($sheet->column($column)));
            }

            $mark = self::decimalMark($cells);

            if ($mark === null) {
                $asks[] = CsvReading::DECIMAL_MARK;
            }
        }

        $format = count($formats) === 1 ? $formats[0] : null;

        // A column of dates in which no date can be read is not one: which column is it, then?
        if ($date !== null && $formats === []) {
            $asks[] = CsvReading::DATE_COLUMN;
        }

        return [
            new CsvAnswers($headings, $hasHeadings, $date, $format, $description, $amount, $out, $in, $mark, $memo, $checkNumber, $balance),
            array_values(array_unique($asks)),
            $formats,
            $proof,
        ];
    }

    /**
     * The first column with one of these names, the names tried in order.
     *
     * @param  list<string>  $headings
     * @param  list<string>  $names
     */
    private static function named(array $headings, array $names): ?string
    {
        $even = [];

        foreach ($headings as $heading) {
            if (strlen($heading) <= 60) {
                // "Check No.", "check_no" and "Check  no:" are one name, and "Amount (USD)" is "amount".
                $name = (string) preg_replace('/\s*\([A-Za-z]{3}\)$/', '', strtolower($heading));
                $even[$heading] = trim((string) preg_replace('/[\s_\-]+/', ' ', $name), ' .:');
            }
        }

        foreach ($names as $name) {
            $found = array_search($name, $even, true);

            if ($found !== false) {
                return (string) $found;
            }
        }

        return null;
    }

    /**
     * The columns the headings left open, from what the cells hold.
     *
     * @param  array<string>  $taken
     * @return array{0: string|null, 1: string|null, 2: string|null, 3: bool} the date, description and amount columns, and whether several could be the amount
     */
    private static function byContent(CsvSheet $sheet, Currency $currency, array $taken, ?string $date, ?string $description, ?string $amount, bool $isPair): array
    {
        $rows = array_slice($sheet->rows, 0, self::SAMPLE_ROWS);
        $dates = [];
        $amounts = [];
        $words = [];

        foreach ($sheet->headings as $index => $heading) {
            if (in_array($heading, $taken, true)) {
                continue;
            }

            $cells = array_filter(array_map(static fn (array $cells): string => $cells[$index] ?? '', $rows), static fn (string $cell): bool => $cell !== '');

            if ($cells === []) {
                continue;
            }

            $dateShare = count(array_filter($cells, DateFormat::anyReads(...))) / count($cells);
            $amountShare = count(array_filter($cells, static fn (string $cell): bool => StatementAmount::isAmount($cell, $currency))) / count($cells);

            if ($dateShare >= 0.5) {
                $dates[$heading] = $dateShare;
            } elseif ($amountShare >= 0.8) {
                // A column with most of its rows empty holds check numbers, say, and no amounts.
                if (count($cells) >= 0.8 * count($rows)) {
                    $amounts[] = $heading;
                }
            } elseif ($amountShare < 0.5) {
                $words[$heading] = array_sum(array_map(strlen(...), $cells)) / count($cells);
            }
        }

        arsort($dates);
        arsort($words);

        return [
            $date ?? self::first($dates),
            $description ?? self::first($words),
            $amount ?? ($isPair ? null : ($amounts[0] ?? null)),
            $amount === null && ! $isPair && count($amounts) > 1,
        ];
    }

    /** @param  array<int|string, float|int>  $columns */
    private static function first(array $columns): ?string
    {
        $first = array_key_first($columns);

        return $first === null ? null : (string) $first;
    }

    /**
     * A date that the format reads and the one with day and month changed over does not.
     *
     * @param  list<string>  $dates
     */
    private static function proof(array $dates, DateFormat $format): ?string
    {
        $other = match ($format) {
            DateFormat::MonthDayYear => DateFormat::DayMonthYear,
            DateFormat::DayMonthYear => DateFormat::MonthDayYear,
            DateFormat::MonthDayShortYear => DateFormat::DayMonthShortYear,
            DateFormat::DayMonthShortYear => DateFormat::MonthDayShortYear,
            default => null,
        };

        foreach ($other === null ? [] : $dates as $date) {
            if ($format->read($date) !== null && $other->read($date) === null) {
                return $date;
            }
        }

        return null;
    }

    /**
     * The decimal mark: the one that most amounts have one or two digits after.
     * Null when the only separators have three digits after them, which is
     * thousands by one mark and decimals by the other.
     *
     * @param  list<string>  $cells
     */
    private static function decimalMark(array $cells): ?string
    {
        $point = 0;
        $comma = 0;
        $threes = 0;

        foreach ($cells as $cell) {
            if ($cell === '' || strlen($cell) > 60 || preg_match('/([.,])(\d+)[^\d.,]*$/D', $cell, $match) !== 1) {
                continue;
            }

            if (strlen($match[2]) >= 3) {
                $threes++;
            } else {
                $match[1] === '.' ? $point++ : $comma++;
            }
        }

        return match (true) {
            $comma > $point => ',',
            $point > 0 => '.',
            $threes > 0 => null,
            default => '.',
        };
    }
}
