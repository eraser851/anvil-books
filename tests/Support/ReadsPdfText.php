<?php

namespace Tests\Support;

/**
 * Reads a PDF the shared renderer made without a PDF library, as
 * tests/Feature/Pdf/PdfRendererTest does: the text drawn on the pages, taken
 * out of the compressed content streams (dompdf writes it as UTF-16 in TJ
 * strings), and the document's title and page count.
 */
trait ReadsPdfText
{
    /** The text drawn on the pages, in order, as UTF-8, each piece followed by a space. */
    protected function pdfText(string $pdf): string
    {
        $text = '';
        preg_match_all('~stream\r?\n(.*?)\nendstream~s', $pdf, $streams);

        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);

            if ($content === false || ! str_contains($content, 'BT')) {
                continue;
            }

            preg_match_all('~\[((?:\((?:\\\\.|[^\\\\)])*\)|[^\]])*)\]\s*TJ|\(((?:\\\\.|[^\\\\)])*)\)\s*Tj~s', $content, $shows, PREG_SET_ORDER);

            foreach ($shows as $show) {
                if (($show[1] ?? '') !== '') {
                    preg_match_all('~\(((?:\\\\.|[^\\\\)])*)\)~s', $show[1], $parts);
                    $literals = $parts[1];
                } else {
                    $literals = [$show[2] ?? ''];
                }

                foreach ($literals as $literal) {
                    $bytes = $this->unescapePdfLiteral($literal);
                    $text .= str_starts_with($bytes, "\xfe\xff") || (strlen($bytes) % 2 === 0 && str_contains($bytes, "\x00"))
                        ? (string) mb_convert_encoding(str_starts_with($bytes, "\xfe\xff") ? substr($bytes, 2) : $bytes, 'UTF-8', 'UTF-16BE')
                        : $bytes;
                }

                $text .= ' ';
            }
        }

        return $text;
    }

    /** The text with every run of spaces made one space, for comparing phrases that dompdf may draw in pieces. */
    protected function pdfWords(string $pdf): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->pdfText($pdf)));
    }

    /**
     * Where each piece of text is drawn: its page (from 1), and the x and y of
     * where it starts, in points from the page's bottom left corner. Only text
     * placed with a plain move (dompdf's "x y Td"), which is every piece that
     * is not turned.
     *
     * @return list<array{page: int, x: float, y: float, text: string}>
     */
    protected function pdfTextPlaces(string $pdf): array
    {
        $places = [];
        $page = 0;
        preg_match_all('~stream\r?\n(.*?)\nendstream~s', $pdf, $streams);

        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);

            if ($content === false || ! str_contains($content, 'BT')) {
                continue;
            }

            $page++;
            preg_match_all('~BT\s+(-?[\d.]+)\s+(-?[\d.]+)\s+Td(.*?)ET~s', $content, $shows, PREG_SET_ORDER);

            foreach ($shows as $show) {
                preg_match_all('~\(((?:\\\\.|[^\\\\)])*)\)~s', $show[3], $parts);
                $text = '';

                foreach ($parts[1] as $literal) {
                    $bytes = $this->unescapePdfLiteral($literal);
                    $text .= str_starts_with($bytes, "\xfe\xff") || (strlen($bytes) % 2 === 0 && str_contains($bytes, "\x00"))
                        ? (string) mb_convert_encoding(str_starts_with($bytes, "\xfe\xff") ? substr($bytes, 2) : $bytes, 'UTF-8', 'UTF-16BE')
                        : $bytes;
                }

                $places[] = ['page' => $page, 'x' => (float) $show[1], 'y' => (float) $show[2], 'text' => $text];
            }
        }

        return $places;
    }

    /** The document's title, from its information dictionary. */
    protected function pdfTitle(string $pdf): ?string
    {
        if (preg_match('~/Title\s*\(((?:\\\\.|[^\\\\)])*)\)~s', $pdf, $match) !== 1) {
            return null;
        }

        $bytes = $this->unescapePdfLiteral($match[1]);

        return str_starts_with($bytes, "\xfe\xff") ? (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE') : $bytes;
    }

    protected function pdfPageCount(string $pdf): int
    {
        return preg_match_all('~/Type\s*/Page(?![a-zA-Z])~', $pdf);
    }

    private function unescapePdfLiteral(string $literal): string
    {
        return (string) preg_replace_callback('~\\\\([0-7]{1,3}|.)~s', static function (array $match): string {
            $escaped = $match[1];

            if (ctype_digit($escaped)) {
                return chr(octdec($escaped) & 0xFF);
            }

            return match ($escaped) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'b' => "\x08",
                'f' => "\x0c",
                default => $escaped,
            };
        }, $literal);
    }
}
