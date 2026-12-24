<?php

namespace App\Banking;

/**
 * The bank's own words for a line as a page or a CSV file shows them (the bank
 * import plan's section B). A bank may write a card's or an account's whole
 * number there. The row keeps its text; what is shown of a run of 12 to 19
 * digits, or of four groups of four, is the last four.
 */
final class BankWords
{
    public static function shown(string $words): string
    {
        return (string) preg_replace('/(?<!\d)(?:\d{8,15}|\d{4}([ .-])\d{4}\1\d{4}\1)(\d{4})(?!\d)/', "\u{2026}\$2", $words);
    }
}
