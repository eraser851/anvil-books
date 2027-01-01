<?php

namespace App\Http\Books;

use App\History\Group;
use App\Ledger\Dates;

/** What the history page says above its lines and where there are none (mockups/books-0.14: BM393, BM394, BM396). */
final class HistoryWords
{
    /** "6 changes to invoices and credit notes in March 2028", "1 change on March 10, 2028" */
    public static function heading(?Group $group, ?string $from, ?string $to, int $count): string
    {
        return number_format($count).' '.self::counted($group, $count).self::dates($from, $to);
    }

    /** "No checks of the books in these dates." */
    public static function none(?Group $group, ?string $from, ?string $to): string
    {
        return 'No '.self::counted($group, 0).($from === null && $to === null ? ' yet.' : ' in these dates.');
    }

    private static function counted(?Group $group, int $count): string
    {
        return $group?->counted($count) ?? ($count === 1 ? 'change' : 'changes');
    }

    /** A whole month or a whole year by its name, and other dates in full. */
    private static function dates(?string $from, ?string $to): string
    {
        return match (true) {
            $from === null && $to === null => '',
            $to === null => ' from '.Dates::words($from),
            $from === null => ' up to '.Dates::words($to),
            $from === $to => ' on '.Dates::words($from),
            str_ends_with($from, '-01-01') && $to === substr($from, 0, 4).'-12-31' => ' in '.substr($from, 0, 4),
            str_ends_with($from, '-01') && substr($from, 0, 7) === substr($to, 0, 7) && (int) substr($to, 8) === cal_days_in_month(CAL_GREGORIAN, (int) substr($to, 5, 2), (int) substr($to, 0, 4)) => ' in '.preg_replace('/ \d+,/', '', Dates::words($from)),
            default => ' from '.Dates::words($from).' to '.Dates::words($to),
        };
    }
}
