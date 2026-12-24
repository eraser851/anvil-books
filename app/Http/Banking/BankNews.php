<?php

namespace App\Http\Banking;

use App\Http\Books\Figures;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Models\BankLine;

/**
 * What was just done, said once on the page the browser goes on to
 * (bank.partials.news): a sentence in bold, sentences after it, and what was
 * not done with its reason, each on a row of its own.
 */
final class BankNews
{
    public const KEY = 'bank_done';

    /**
     * @param  'success'|'warning'|'info'  $tone
     * @param  list<string>  $words  sentences
     * @param  list<array{0: string, 1: string}>  $not  what was not done, and why
     * @param  array{text: string, href: string}|null  $link
     * @return array{tone: string, title: string, words: list<string>, not: list<array{0: string, 1: string}>, link: array{text: string, href: string}|null}
     */
    public static function of(string $tone, string $title, array $words = [], array $not = [], ?array $link = null): array
    {
        return ['tone' => $tone, 'title' => $title, 'words' => $words, 'not' => $not, 'link' => $link];
    }

    /** "the bank's line of August 12, 2027, NORTHGATE PARKING, −7.50" */
    public static function line(BankLine $line): string
    {
        return sprintf('the bank\'s line of %s, %s, %s', Figures::words(Dates::plain($line->line_date)), BankPages::words($line), Settling::plain($line->amount_minor));
    }
}
