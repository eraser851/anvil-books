<?php

namespace Tests\Support;

use Anvil\Core\Money;
use DOMElement;
use DOMXPath;

/**
 * Reads figures out of the ledger's pages: a table's rows by its caption, and
 * an amount written as the pages write it (no symbol; "(5,310.00)" on the
 * other side of a statement; an empty Debit or Credit cell for zero).
 */
trait ReadsBookPages
{
    use AssertsStrictMarkup;

    protected static function plainCents(int $cents): string
    {
        return Money::ofMinor(abs($cents))->plain();
    }

    protected static function cellCents(int $cents): string
    {
        return $cents === 0 ? '' : self::plainCents($cents);
    }

    protected static function bracketedCents(int $cents): string
    {
        return $cents < 0 ? '('.self::plainCents($cents).')' : self::plainCents($cents);
    }

    /** @return list<list<string>> the rows of the table with this caption: each cell's text */
    protected function tableRows(string $html, string $caption, string $part = 'tbody'): array
    {
        $xpath = new DOMXPath($this->loadHtml($html));
        $rows = [];

        foreach ($xpath->query("//table[caption[contains(., '{$caption}')]]/{$part}/tr") as $tr) {
            $cells = [];

            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement) {
                    $cells[] = trim((string) preg_replace('/\s+/u', ' ', $cell->textContent));
                }
            }

            $rows[] = $cells;
        }

        $this->assertNotSame([], $rows, "a table captioned {$caption}");

        return $rows;
    }

    /** The page says each of these as text: tags left out, quotes however the HTML writes them. */
    protected function assertPageSays(string $html, string ...$texts): void
    {
        $plain = (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('~</?(dt|dd|td|th|tr|li|p|div|h[1-6]|ul|ol|dl|section|table|caption|thead|tbody|tfoot|label|legend|button|option|select|br)\b[^>]*>~i', ' ', $html)), ENT_QUOTES | ENT_HTML5));

        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $plain);
        }
    }

    /** @return array<string, string> a statement's lines: label => amount */
    protected function statementLines(string $html, string $caption): array
    {
        $lines = [];

        foreach ($this->tableRows($html, $caption) as $row) {
            if (count($row) === 2) {
                $lines[$row[0]] = $row[1];
            }
        }

        return $lines;
    }
}
