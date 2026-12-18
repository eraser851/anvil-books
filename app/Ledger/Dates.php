<?php

namespace App\Ledger;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Plain dates as the ledger keeps them: "2026-03-31", compared as text (the
 * same order as the calendar), never through an engine's date functions.
 */
final class Dates
{
    /** Whether a string is a real calendar date written as YYYY-MM-DD. */
    public static function isDate(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts) !== 1) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /** The date, or an exception naming what is wrong: a date that is not one is a mistake in the code. */
    public static function require(string $date): string
    {
        if (! self::isDate($date)) {
            throw new InvalidArgumentException("\"{$date}\" is not a date written as YYYY-MM-DD.");
        }

        return $date;
    }

    /** The first ten characters of a stored date or moment ("2026-03-31 00:00:00" reads as "2026-03-31"). */
    public static function plain(string $stored): string
    {
        return substr(trim($stored), 0, 10);
    }

    public static function isMonthEnd(string $date): bool
    {
        return self::require($date) === self::monthEnd($date);
    }

    /** The last day of the date's month. */
    public static function monthEnd(string $date): string
    {
        return self::parse($date)->endOfMonth()->format('Y-m-d');
    }

    /** "January 31, 2027": a date as a sentence says it. */
    public static function words(string $date): string
    {
        return self::parse($date)->format('F j, Y');
    }

    public static function addDays(string $date, int $days): string
    {
        return self::parse($date)->addDays($days)->format('Y-m-d');
    }

    public static function parse(string $date): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', self::require($date), 'UTC');

        if (! $parsed instanceof CarbonImmutable) {
            throw new InvalidArgumentException("\"{$date}\" is not a date written as YYYY-MM-DD.");
        }

        return $parsed;
    }
}
