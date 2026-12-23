<?php

namespace Tests\Unit\Statements;

use Anvil\Platform\Statements\Csv\CsvReading;
use Anvil\Platform\Statements\ReadLimits;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementReader;
use Anvil\Platform\Statements\StatementRefusal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What holds for every kind of statement file: the format from the content, encodings, limits, and the words. */
class StatementReaderTest extends TestCase
{
    use ReadsStatementSamples;

    private const CSV = "Date,Description,Amount\n10/13/2026,%s,-5.00\n";

    private static function ofx(string $header, string $name): string
    {
        return $header.'<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>USD<BANKACCTFROM><BANKID>1<ACCTID>12345678</BANKACCTFROM><BANKTRANLIST>'
            ."<STMTTRN><DTPOSTED>20261013<TRNAMT>-5.00<NAME>{$name}</STMTTRN></BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>";
    }

    /** @return array<string, array{string, string, string}> bytes, encoding and description */
    public static function encodings(): array
    {
        $csv = static fn (string $name): string => sprintf(self::CSV, $name);
        $utf16 = static fn (string $text, string $unit): string => implode('', array_map(static fn (string $char): string => pack($unit, ord($char)), str_split($text)));
        // A piano, U+1F3B9, which UTF-16 writes in two halves.
        $piano = ['v' => "\x3C\xD8\xB9\xDF", 'n' => "\xD8\x3C\xDF\xB9"];

        return [
            'ASCII' => [$csv('CAFE'), 'UTF-8', 'CAFE'],
            'UTF-8' => [$csv('CAFÉ'), 'UTF-8', 'CAFÉ'],
            'UTF-8 with its mark' => ["\xEF\xBB\xBF".$csv('CAFÉ'), 'UTF-8', 'CAFÉ'],
            'Windows-1252' => [$csv("CAF\xC9 \x80 \x92"), 'Windows-1252', 'CAFÉ € ’'],
            'UTF-16, low byte first' => ["\xFF\xFE".str_replace($utf16('@', 'v'), $piano['v'], $utf16($csv('SHOP @'), 'v')), 'UTF-16', "SHOP \u{1F3B9}"],
            'UTF-16, high byte first' => ["\xFE\xFF".str_replace($utf16('@', 'n'), $piano['n'], $utf16($csv('SHOP @'), 'n')), 'UTF-16', "SHOP \u{1F3B9}"],
            'OFX that says 1252' => [self::ofx("OFXHEADER:100\nENCODING:USASCII\nCHARSET:1252\n", "CAF\xC9"), 'Windows-1252', 'CAFÉ'],
            // The header is taken at its word, even where the bytes would also be UTF-8.
            'OFX that says 1252 and is written in UTF-8, as banks do' => [self::ofx("OFXHEADER:100\nENCODING:USASCII\nCHARSET:1252\n", 'CAFÉ'), 'UTF-8', 'CAFÉ'],
            'XML that says Windows-1252 and is written in UTF-8' => [self::ofx('<?xml version="1.0" encoding="windows-1252"?>', 'CAFÉ'), 'UTF-8', 'CAFÉ'],
            'OFX that says UTF-8' => [self::ofx("OFXHEADER:100\nENCODING:UTF-8\nCHARSET:NONE\n", 'CAFÉ'), 'UTF-8', 'CAFÉ'],
            'OFX that says Unicode' => [self::ofx("OFXHEADER:100\nENCODING:UNICODE\nCHARSET:NONE\n", 'CAFÉ'), 'UTF-8', 'CAFÉ'],
            'OFX that says no more than ASCII' => [self::ofx("OFXHEADER:100\nENCODING:USASCII\nCHARSET:NONE\n", "CAF\xC9"), 'Windows-1252', 'CAFÉ'],
            'XML that says Windows-1252' => [self::ofx('<?xml version="1.0" encoding="windows-1252"?>', "CAF\xC9"), 'Windows-1252', 'CAFÉ'],
            'XML that says Latin-1 and is ASCII' => [self::ofx('<?xml version="1.0" encoding="ISO-8859-1"?>', 'CAFE'), 'UTF-8', 'CAFE'],
        ];
    }

    #[DataProvider('encodings')]
    public function test_the_encodings_that_are_read(string $bytes, string $encoding, string $description): void
    {
        $file = $this->read($bytes);

        $this->assertSame([$encoding, $description], [$file->encoding, $file->statements[0]->lines[0]->description]);
    }

    /** @return array<string, array{string, string|null}> bytes, and the name in the refusal */
    public static function otherEncodings(): array
    {
        return [
            'UTF-16 without its mark' => ["D\0a\0t\0e\0,\0A\0m\0o\0u\0n\0t\0", 'UTF-16 without its mark'],
            'UTF-32' => ["\xFF\xFE\0\0D\0\0\0", 'UTF-32'],
            'half a UTF-16 character' => ["\xFF\xFED\0a", null],
            'a UTF-16 half alone' => ["\xFF\xFE\x3C\xD8D\0", null],
            'a UTF-8 mark over other bytes' => ["\xEF\xBB\xBF".sprintf(self::CSV, "CAF\xC9"), null],
            'a byte Windows-1252 does not have' => [sprintf(self::CSV, "CAF\x81"), null],
            'OFX that says UTF-8 and is not' => [self::ofx("OFXHEADER:100\nENCODING:UTF-8\n", "CAF\xC9"), null],
            'XML that says Latin-1' => [self::ofx('<?xml version="1.0" encoding="ISO-8859-1"?>', "CAF\xC9"), 'ISO-8859-1'],
            'OFX that says 1251' => [self::ofx("OFXHEADER:100\nENCODING:USASCII\nCHARSET:1251\n", "CAF\xC9"), '1251'],
            'XML with a damaged name' => [self::ofx("<?xml version=\"1.0\" encoding=\"UTF-8\xFF standalone=\"no\"?>", 'CAFE'), null],
            'XML that says Shift JIS' => [self::ofx('<?xml version="1.0" encoding="Shift_JIS"?>', 'CAFE'), 'Shift_JIS'],
        ];
    }

    #[DataProvider('otherEncodings')]
    public function test_any_other_encoding_is_refused_by_name(string $bytes, ?string $name): void
    {
        $refusal = $this->refusal($bytes, StatementRefusal::ENCODING);

        $this->assertSame($name, $refusal->text);
        $this->assertStringContainsString('encoding '.($name ?? 'that is not read'), $refusal->sentence());
    }

    public function test_files_that_are_not_text_or_empty(): void
    {
        foreach (['', " \r\n\t ", "\xEF\xBB\xBF", "\xEF\xBB\xBF\n", "\xFF\xFE"] as $empty) {
            $this->refusal($empty, StatementRefusal::EMPTY);
        }

        $this->assertNull($this->refusal("Date,Amount\n\0\0\0", StatementRefusal::NOT_TEXT)->text);
        // A workbook given for a CSV file.
        $this->assertSame('excel_workbook', $this->refusal("PK\x03\x04\x14\0\0\0xl/workbook.xml\0", StatementRefusal::NOT_TEXT)->text);
        // The end-of-file byte of old programs is no part of the text.
        $this->assertCount(1, $this->read(sprintf(self::CSV, 'SHOP')."\x1A")->statements[0]->lines);
    }

    public function test_the_limits_are_the_callers(): void
    {
        $bytes = sprintf(self::CSV, 'SHOP')."10/14/2026,SHOP,-6.00\n";
        $read = static fn (string $bytes, int $maxBytes, int $maxLines): StatementFile|StatementRefusal => (new StatementReader)->read($bytes, new ReadLimits($maxBytes, $maxLines), 'USD');

        $this->assertInstanceOf(StatementFile::class, $read($bytes, strlen($bytes), 2));
        $this->assertSame([StatementRefusal::TOO_LARGE, strlen($bytes) - 1], [($refusal = $read($bytes, strlen($bytes) - 1, 2))->reason, $refusal->limit]);
        $this->assertSame([StatementRefusal::TOO_MANY_LINES, 1], [($refusal = $read($bytes, 1000, 1))->reason, $refusal->limit]);

        // Every account of an OFX file counts.
        $ofx = self::sample('tarnbrook-card-and-savings.qfx');
        $this->assertInstanceOf(StatementFile::class, $read($ofx, 5000, 20));
        $this->assertSame('This file has more than 19 lines, the most that is read. Download a shorter period.', $read($ofx, 5000, 19)->sentence());

        // One byte over 5 MB, as the bank fixture has it.
        $this->assertSame(StatementRefusal::TOO_LARGE, self::reading(str_repeat("a\n", 2621440).'a')->reason);

        $this->expectException(InvalidArgumentException::class);
        new ReadLimits(0, 1);
    }

    public function test_every_reason_has_a_neutral_sentence_of_its_own(): void
    {
        $sentences = [];

        foreach (StatementRefusal::REASONS as $reason) {
            foreach ([new StatementRefusal($reason), new StatementRefusal($reason, 4, 3, 'ZEBRA <b>', 10)] as $refusal) {
                $sentence = $refusal->sentence();
                $this->assertMatchesRegularExpression('/^[A-Z].*\.$/s', $sentence);
                $this->assertDoesNotMatchRegularExpression('/anvil|books|keep|household|business|zebra|cannot be read as a statement/i', $sentence, $reason);
            }

            $sentences[] = $sentence;
        }

        $this->assertCount(count(StatementRefusal::REASONS), array_unique($sentences));
        $constants = array_filter((new \ReflectionClass(StatementRefusal::class))->getConstants(), is_string(...));
        $this->assertEqualsCanonicalizing(array_values($constants), StatementRefusal::REASONS);
    }

    public function test_what_could_not_be_read_is_cut_between_characters(): void
    {
        $this->assertSame(str_repeat('é', 29).'a', (new StatementRefusal(StatementRefusal::DATE_NOT_READ, text: str_repeat('é', 29).'aé€'))->text);
        $this->assertSame(str_repeat('é', 30), (new StatementRefusal(StatementRefusal::DATE_NOT_READ, text: str_repeat('é', 40)))->text);
    }

    public function test_the_readers_know_nothing_of_the_application_or_the_moment(): void
    {
        $files = glob(dirname(__DIR__, 3).'/packages/platform/src/Statements/{*,*/*}.php', GLOB_BRACE) ?: [];
        $this->assertGreaterThan(15, count($files));

        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            // Nor of an extension the packages do not ask for.
            $this->assertDoesNotMatchRegularExpression('/\bApp\\\\|Illuminate|\bDB::|\bconfig\(|\bapp\(|\bsession\(|\bcache\(|\bnow\(|(?<!::|function )\b(?:time|date)\(|\bfile_\w+\(|\bfopen|\bgetenv|\benv\(|\bmb_|\biconv|simplexml|DOMDocument|Currency::current/i', $code, basename($file));
            $this->assertDoesNotMatchRegularExpression('/\bbooks\b|household|\bledger\b/i', $code, basename($file));
        }
    }

    public function test_a_column_question_carries_what_the_page_shows(): void
    {
        $file = $this->read("Date,Description,Amount\n03/04/2026,SHOP,-5.00\n");

        $this->assertSame([CsvReading::DATE_ORDER], $file->csv->asks);
        $this->assertSame([2 => ['03/04/2026', 'SHOP', '-5.00']], $file->csv->firstRows);
    }
}
