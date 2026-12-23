<?php

namespace Anvil\Platform\Statements;

use Anvil\Core\Currency;
use Anvil\Platform\Files\FileKind;
use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\CsvReader;
use Anvil\Platform\Statements\Ofx\OfxReader;

/**
 * Reads a bank's or a card company's statement file: CSV and other separated
 * text, OFX 1.x (tags) and 2.x (XML), and QFX.
 *
 * Bytes go in; what the file holds comes out, or the reason it is refused.
 * It never throws for what a file holds. What the file is comes from its
 * content; its name is not asked for. It looks at nothing but its arguments:
 * no database, clock, session, setting or file.
 *
 * It keeps to what the bank wrote. Signs are not turned round, an id used twice
 * is given twice, and a line is never passed over: a date or an amount that
 * cannot be read refuses the whole file and names the line. What a line means,
 * whether it is new, and which account it belongs to are the application's.
 *
 * A CSV file says little about itself, so it may need a person: when its
 * columns, the order of its dates or its decimal mark could be taken two ways,
 * the file comes back with no statements and the questions in `csv->asks`.
 * Read it again with the answers (CsvAnswers), which an application can keep
 * for the next file with the same headings.
 */
final class StatementReader
{
    /**
     * @param  string  $currency  the three letters of the currency amounts are read in where the file names none, as a CSV file never does; it decides how many digits follow the decimal mark
     * @param  CsvAnswers|null  $answers  for a CSV file; used only when its headings are the ones they answer
     */
    public function read(string $bytes, ReadLimits $limits, string $currency, ?CsvAnswers $answers = null): StatementFile|StatementRefusal
    {
        $currency = Currency::of($currency);

        try {
            return $this->readFile($bytes, $limits, $currency, $answers);
        } catch (StatementRefused $refused) {
            return $refused->refusal;
        }
    }

    /** @throws StatementRefused */
    private function readFile(string $bytes, ReadLimits $limits, Currency $currency, ?CsvAnswers $answers): StatementFile
    {
        if (strlen($bytes) > $limits->maxBytes) {
            throw StatementRefused::because(StatementRefusal::TOO_LARGE, limit: $limits->maxBytes);
        }

        if (trim($bytes, " \t\r\n\0\f\v") === '') {
            throw StatementRefused::because(StatementRefusal::EMPTY);
        }

        if (FileKind::sniff(ltrim(substr($bytes, 0, 1024), "\xEF\xBB\xBF \t\r\n")) === FileKind::PDF) {
            throw StatementRefused::because(StatementRefusal::PDF);
        }

        try {
            [$text, $encoding] = TextEncoding::decode($bytes);
        } catch (StatementRefused $refused) {
            throw $this->notText($bytes) ?? $refused;
        }

        // Old programs end a text with this byte.
        $text = rtrim($text, "\x1A");

        if (str_contains($text, "\0")) {
            throw $this->notText($bytes) ?? StatementRefused::because(StatementRefusal::NOT_TEXT);
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);

        if (trim($text) === '') {
            throw StatementRefused::because(StatementRefusal::EMPTY);
        }

        $start = substr($text, 0, 8192);

        if (preg_match('/<OFX[\s>]/i', $start, $match, PREG_OFFSET_CAPTURE) === 1) {
            return (new OfxReader)->read($text, $match[0][1], $encoding, $limits, $currency);
        }

        if (preg_match('/^\s*<(?:!doctype\s+html|html|head|body)\b/i', $start) === 1 || (preg_match('/^\s*</', $start) === 1 && preg_match('/<(?:html|head|body|script|form)\b/i', $start) === 1)) {
            throw StatementRefused::because(StatementRefusal::WEB_PAGE);
        }

        // The beginnings of an OFX file and nothing after them, or some other kind of XML.
        if (stripos($start, 'OFXHEADER') !== false) {
            throw StatementRefused::because(StatementRefusal::NO_STATEMENT);
        }

        if (preg_match('/^\s*<[?!A-Za-z]/', $start) === 1) {
            throw StatementRefused::because(StatementRefusal::NOT_A_STATEMENT);
        }

        return (new CsvReader)->read($text, $encoding, $limits, $currency, $answers);
    }

    /** The refusal of bytes that are a kind of file with a name, such as a workbook given for a CSV file. */
    private function notText(string $bytes): ?StatementRefused
    {
        $kind = FileKind::sniff($bytes) !== null ? 'picture' : FileKind::lookalike($bytes);

        return in_array($kind, [null, 'plain_text', 'web_page', 'svg_drawing'], true)
            ? null
            : StatementRefused::because(StatementRefusal::NOT_TEXT, text: $kind);
    }
}
