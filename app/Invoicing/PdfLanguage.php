<?php

namespace App\Invoicing;

/**
 * Names a PDF's language (/Lang in its catalog), which the shared renderer's
 * library does not write from the page's lang attribute, so a screen reader
 * reads the document in the right language. The PDF is the renderer's own
 * output: a catalog object and a plain cross-reference table. The entry is
 * put just after "/Type /Catalog", and every offset after it in the table,
 * and the table's own offset, moved by the bytes added. A PDF of any other
 * shape, or one that names a language already, is returned unchanged.
 */
final class PdfLanguage
{
    public static function add(string $pdf, string $language): string
    {
        if (preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D', $language) !== 1) {
            throw new \InvalidArgumentException('A language is a tag such as "en-US".');
        }

        if (preg_match('~/Root\s+(\d+)\s+0\s+R~', $pdf, $root) !== 1
            || preg_match('~(?:^|[\r\n])'.$root[1].'\s+0\s+obj\s*<<\s*/Type\s*/Catalog~', $pdf, $catalog, PREG_OFFSET_CAPTURE) !== 1
            || preg_match('~startxref\s+(\d+)\s+%%EOF\s*$~', $pdf, $start, PREG_OFFSET_CAPTURE) !== 1
            || str_contains($pdf, '/Lang')) {
            return $pdf;
        }

        $at = $catalog[0][1] + strlen($catalog[0][0]);
        $insert = "\n/Lang ({$language})";
        $delta = strlen($insert);
        $xref = (int) $start[1][0];

        if (substr($pdf, $xref, 4) !== 'xref' || $xref < $at) {
            return $pdf;
        }

        $tableEnd = strpos($pdf, 'trailer', $xref);

        if ($tableEnd === false) {
            return $pdf;
        }

        $table = (string) preg_replace_callback('~^(\d{10}) (\d{5}) n~m', static function (array $entry) use ($at, $delta): string {
            $offset = (int) $entry[1];

            return sprintf('%010d %s n', $offset > $at ? $offset + $delta : $offset, $entry[2]);
        }, substr($pdf, $xref, $tableEnd - $xref));

        $tail = substr($pdf, $tableEnd, $start[1][1] - $tableEnd).($xref + $delta).substr($pdf, $start[1][1] + strlen($start[1][0]));

        return substr($pdf, 0, $at).$insert.substr($pdf, $at, $xref - $at).$table.$tail;
    }
}
