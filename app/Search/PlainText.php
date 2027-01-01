<?php

namespace App\Search;

use Normalizer;

/**
 * How the search reads a text, typed or kept in the books, before it compares
 * the two: capitals, accents, curly quotes and spaces make no difference.
 *
 *  - a capital is its small letter;
 *  - a letter with a mark is the plain letter ("Dvořák" is "dvorak"), however
 *    it is written: "é" as one character or as an "e" and an accent after it.
 *    A letter that is not a plain one with a mark (ø, ß, æ, ł) is only itself;
 *  - a curly apostrophe or quotation mark is the straight one;
 *  - spaces, tabs and line breaks in a row are one space, and none at the ends.
 *
 * The app compares and not the database, because SQLite, MySQL and MariaDB each
 * have rules of their own for capitals and accents: this way a search finds the
 * same on all three.
 *
 * Normalizer is PHP's intl extension, which the desktop app has; where PHP has
 * none, Symfony's polyfill, which Laravel brings along, gives the same class.
 */
final class PlainText
{
    private const QUOTES = [
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{201B}" => "'",
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{201F}" => '"',
    ];

    public static function of(string $text): string
    {
        // Most of what a business writes is plain ASCII on one line, which needs none of the rest.
        if (preg_match('/[^\x20-\x7E]/', $text) === 1) {
            $apart = Normalizer::normalize(strtr(mb_scrub($text, 'UTF-8'), self::QUOTES), Normalizer::FORM_D);
            $text = (string) preg_replace(['/\p{Mn}+/u', '/\s+/u'], ['', ' '], (string) $apart);
            // The simple folding is letter for letter: it does not make "ss" of an ß.
            $text = mb_convert_case($text, MB_CASE_FOLD_SIMPLE, 'UTF-8');
        } else {
            $text = strtolower($text);
        }

        return trim(str_contains($text, '  ') ? (string) preg_replace('/ {2,}/', ' ', $text) : $text, ' ');
    }
}
