<?php

namespace App\Http\Books;

use Anvil\Core\Money;
use App\Ledger\Dates;

/**
 * How the ledger's pages write amounts and dates (mockups/books-0.6, NOTES.md
 * section 2): no currency symbol in a table of figures, a symbol in a
 * sentence; an amount below zero in brackets on a statement; "Jan 31, 2027"
 * in a table cell and "January 31, 2027" in a sentence.
 */
final class Figures
{
    /** "1,284.57" in a Debit or Credit column, or nothing when it is zero (an empty cell is no balance). */
    public static function cell(Money $amount): string
    {
        return $amount->isZero() ? '' : $amount->plain();
    }

    /** "1,284.57", or "0.00": a figure in a table that always shows one. */
    public static function plain(Money $amount): string
    {
        return $amount->plain();
    }

    /** "(1,284.57)" below zero, "1,284.57" otherwise: a statement's figure, without the symbol. */
    public static function bracketed(Money $amount): string
    {
        return $amount->isNegative() ? '('.$amount->plain().')' : $amount->plain();
    }

    /** "$1,284.57" in a sentence; below zero in brackets, as the statements write it. */
    public static function money(Money $amount): string
    {
        return $amount->formatBracketed();
    }

    /** "Jan 31, 2027", for a table cell. */
    public static function short(string $date): string
    {
        return Dates::parse($date)->format('M j, Y');
    }

    /** "January 31, 2027", for a sentence. */
    public static function words(string $date): string
    {
        return Dates::words($date);
    }

    /** "333 bytes", "47 KB", "1.5 MB": a file's size, in round figures. */
    public static function fileSize(int $bytes): string
    {
        return match (true) {
            $bytes < 1024 => self::count($bytes, 'byte', 'bytes'),
            $bytes < 1048576 => number_format(intdiv($bytes, 1024)).' KB',
            default => rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.').' MB',
        };
    }

    /** "1 entry", "3 entries": a count with its noun. */
    public static function count(int $count, string $one, string $many): string
    {
        return number_format($count).' '.($count === 1 ? $one : $many);
    }
}
