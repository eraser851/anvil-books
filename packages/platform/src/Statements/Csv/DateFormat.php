<?php

namespace Anvil\Platform\Statements\Csv;

/**
 * The ways a CSV file writes its dates.
 *
 * A time after the date ("10/03/2026 12:00:00 AM", "2026-10-03T00:00:00") is
 * passed over: the day is the one written. The numbers may be parted by "/",
 * "-" or ".".
 */
enum DateFormat: string
{
    case MonthDayYear = 'MM/DD/YYYY';
    case DayMonthYear = 'DD/MM/YYYY';
    case YearMonthDay = 'YYYY-MM-DD';
    case MonthDayShortYear = 'M/D/YY';
    case DayMonthShortYear = 'D/M/YY';
    case Compact = 'YYYYMMDD';
    case Named = 'Month name';

    /** The longest cell tried as a date, in bytes. */
    private const LONGEST = 40;

    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /** The day a text gives in this format, YYYY-MM-DD, or null when it is not one, or no real day. */
    public function read(string $text): ?string
    {
        $text = self::withoutTime($text);

        if ($text === null) {
            return null;
        }

        $parts = match ($this) {
            self::Named => self::named($text),
            self::Compact => preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $text, $m) === 1 ? [$m[1], $m[2], $m[3]] : null,
            self::YearMonthDay => preg_match('/^(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/D', $text, $m) === 1 ? [$m[1], $m[2], $m[3]] : null,
            self::MonthDayYear => preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/D', $text, $m) === 1 ? [$m[3], $m[1], $m[2]] : null,
            self::DayMonthYear => preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/D', $text, $m) === 1 ? [$m[3], $m[2], $m[1]] : null,
            self::MonthDayShortYear => preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2})$/D', $text, $m) === 1 ? ['20'.$m[3], $m[1], $m[2]] : null,
            self::DayMonthShortYear => preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2})$/D', $text, $m) === 1 ? ['20'.$m[3], $m[2], $m[1]] : null,
        };

        if ($parts === null) {
            return null;
        }

        [$year, $month, $day] = array_map(intval(...), $parts);

        return $year >= 1900 && $year <= 2199 && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** Whether any format reads the text as a real day. */
    public static function anyReads(string $text): bool
    {
        foreach (self::cases() as $format) {
            if ($format->read($text) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The formats that read the most of a column's dates: one, or the two that
     * read the same dates with the month and the day changed over. None when no
     * date can be read.
     *
     * @param  list<string>  $dates
     * @return list<self>
     */
    public static function fitting(array $dates): array
    {
        $counts = [];

        foreach (self::cases() as $format) {
            $counts[$format->value] = count(array_filter($dates, static fn (string $date): bool => $format->read($date) !== null));
        }

        $most = max($counts);
        $fits = array_values(array_filter(self::cases(), static fn (self $format): bool => $counts[$format->value] === $most));

        if ($most === 0) {
            return [];
        }

        foreach ([[self::MonthDayYear, self::DayMonthYear], [self::MonthDayShortYear, self::DayMonthShortYear]] as $pair) {
            if (in_array($pair[0], $fits, true) && in_array($pair[1], $fits, true)) {
                return $pair;
            }
        }

        // Two unlike formats read half the column each: either leaves a date that is refused by its line.
        return [$fits[0]];
    }

    private static function withoutTime(string $text): ?string
    {
        $text = trim($text);

        if ($text === '' || strlen($text) > self::LONGEST) {
            return null;
        }

        return trim((string) preg_replace('/[T ]+\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?\s*(?:[AaPp]\.?[Mm]\.?)?\s*(?:Z|[+-]\d{2}:?\d{2})?$/D', '', $text));
    }

    /** @return array{0: string, 1: int, 2: string}|null year, month and day of "Oct 3, 2026" or "3-Oct-2026" */
    private static function named(string $text): ?array
    {
        if (preg_match('/^([A-Za-z]{3,9})\.?[\s\-]+(\d{1,2}),?[\s\-]+(\d{4}|\d{2})$/D', $text, $m) === 1) {
            [, $name, $day, $year] = $m;
        } elseif (preg_match('/^(\d{1,2})[\s\-]+([A-Za-z]{3,9})\.?,?[\s\-]+(\d{4}|\d{2})$/D', $text, $m) === 1) {
            [, $day, $name, $year] = $m;
        } else {
            return null;
        }

        $name = strtolower($name) === 'sept' ? 'sep' : strtolower($name);

        foreach (self::MONTHS as $index => $month) {
            if (str_starts_with($month, $name)) {
                return [strlen($year) === 2 ? '20'.$year : $year, $index + 1, $day];
            }
        }

        return null;
    }
}
