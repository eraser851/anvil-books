<?php

namespace Tests\Unit\Statements;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\DateFormat;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementLine;
use Anvil\Platform\Statements\StatementRefusal;
use ErrorException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Bad files are safe: every sample, the bank fixture's included, damaged 2,000
 * times in all, is refused or read, with no exception, no PHP warning, no long
 * wait and no great use of memory.
 *
 * The damage is drawn from a fixed seed, so a failure repeats; its message
 * names the sample and the try. ANVIL_STATEMENTS_SEED and
 * ANVIL_STATEMENTS_TRIES run other damage, or more of it:
 *
 *     ANVIL_STATEMENTS_SEED=7 ANVIL_STATEMENTS_TRIES=50000 php vendor/bin/phpunit --filter DamagedStatementFilesTest
 */
class DamagedStatementFilesTest extends TestCase
{
    use ReadsStatementSamples;

    private const SEED = 20271223;

    private const TRIES = 2000;

    /** One small damaged file takes about a millisecond. This is a hang, not a slow computer. */
    private const SECONDS_FOR_ONE = 5.0;

    private const SECONDS_FOR_FIVE_MEGABYTES = 30.0;

    /** Above what was in use before, for a file of a few kilobytes. */
    private const MEMORY_FOR_ONE = 8 * 1024 * 1024;

    /** Above what was in use before, for the largest file: well inside PHP's usual limit of 128 MB. */
    private const MEMORY_FOR_FIVE_MEGABYTES = 80 * 1024 * 1024;

    protected function setUp(): void
    {
        set_error_handler(static fn (int $level, string $message, string $file, int $line) => throw new ErrorException($message, 0, $level, $file, $line));
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    /** @return array<string, string> */
    private static function samples(): array
    {
        $samples = [];

        foreach ([self::SAMPLES, __DIR__.'/../../Support/LarkspurBank/files/'] as $folder) {
            foreach (glob($folder.'*') ?: [] as $path) {
                $samples[basename(dirname($path, 2)).'/'.basename($path)] = (string) file_get_contents($path);
            }
        }

        return $samples;
    }

    public function test_two_thousand_damaged_files_are_refused_or_read(): void
    {
        $seed = (int) (getenv('ANVIL_STATEMENTS_SEED') ?: self::SEED);
        $tries = max(1, (int) (getenv('ANVIL_STATEMENTS_TRIES') ?: self::TRIES));
        $random = new Randomizer(new Mt19937($seed));
        $samples = self::samples();
        $names = array_keys($samples);
        $this->assertCount(31, $names);
        $outcomes = ['read' => 0, 'asked' => 0, 'refused' => 0];

        for ($try = 0; $try < $tries; $try++) {
            $name = $names[$try % count($names)];
            $kinds = ['cut short', 'bytes changed', 'lines repeated', 'a tag taken out', 'tags left open', 'bytes put in'];
            $kind = $kinds[$random->getInt(0, count($kinds) - 1)];
            $bytes = self::damage($samples[$name], $kind, $random);
            $where = "seed {$seed}, try {$try}, {$name}, {$kind}";

            memory_reset_peak_usage();
            $before = memory_get_usage();
            $started = hrtime(true);
            $result = self::reading($bytes);

            if ($result instanceof StatementFile && $result->needsAnswers() && $result->csv->columns->date !== null) {
                // Go on to the lines, as a person would who answers month first.
                $given = $result->csv->columns->toArray();
                $given['date_format'] ??= DateFormat::MonthDayYear->value;
                $given['decimal_mark'] ??= '.';
                $result = self::reading($bytes, CsvAnswers::fromArray($given));
            }

            $this->assertLessThan(self::SECONDS_FOR_ONE, (hrtime(true) - $started) / 1e9, "Slow: {$where}");
            $this->assertLessThan(self::MEMORY_FOR_ONE, memory_get_peak_usage() - $before, "Memory: {$where}");
            $this->assertSound($result, $where);

            if ($kind === 'cut short' && $result instanceof StatementFile && $result->format !== StatementFile::CSV) {
                $this->assertStringContainsStringIgnoringCase('</OFX>', str_replace("\0", '', $bytes), "Read, though its end is missing: {$where}");
            }

            // A lost tag may refuse the file; read, it has every line with its day and amount. (An id or a name can
            // run into the text after it, where the bank writes a transaction on one line: nothing there shows it.)
            if ($kind === 'a tag taken out' && $result instanceof StatementFile && $result->format !== StatementFile::CSV) {
                $whole = self::reading($samples[$name]);
                $this->assertSame($whole instanceof StatementFile ? self::money($whole) : [], self::money($result), "Read otherwise than the whole file: {$where}");
            }

            $outcomes[$result instanceof StatementRefusal ? 'refused' : ($result->needsAnswers() ? 'asked' : 'read')]++;
        }

        $this->assertSame($tries, array_sum($outcomes));

        // The damage is neither so light nor so heavy that the test shows nothing.
        if ($tries >= self::TRIES) {
            $this->assertGreaterThan($tries / 10, $outcomes['read'], json_encode($outcomes));
            $this->assertGreaterThan($tries / 10, $outcomes['refused'], json_encode($outcomes));
        }

        if (getenv('ANVIL_STATEMENTS_REPORT') === '1') {
            fwrite(STDERR, "\nStatements, seed {$seed}: ".json_encode($outcomes)."\n");
        }
    }

    private function assertSound(StatementFile|StatementRefusal $result, string $where): void
    {
        if ($result instanceof StatementRefusal) {
            $this->assertContains($result->reason, StatementRefusal::REASONS, $where);
            $this->assertNotSame('', $result->sentence(), $where);
            // What it repeats of the file can be shown on a page.
            $this->assertSame(1, preg_match('//u', (string) $result->text), $where);

            return;
        }

        $this->assertSame($result->needsAnswers(), $result->statements === [], $where);
        $number = 0;

        foreach ($result->statements as $statement) {
            foreach ($statement->lines as $line) {
                $this->assertSame(++$number, $line->number, $where);
                $this->assertGreaterThan(0, $line->fileLine, $where);
                $this->assertMatchesRegularExpression('/^(19|20|21)\d\d-\d\d-\d\d$/D', $line->date, $where);
                $this->assertSame(1, preg_match('//u', $line->description.$line->memo.$line->checkNumber.$line->bankId.$line->type), $where);
            }
        }
    }

    /** @return list<array{string, int}> */
    private static function money(StatementFile $file): array
    {
        $lines = array_merge(...array_map(static fn ($statement): array => $statement->lines, $file->statements));

        return array_map(static fn (StatementLine $line): array => [$line->date, $line->amountMinor], $lines);
    }

    private static function damage(string $bytes, string $kind, Randomizer $random): string
    {
        $length = strlen($bytes);
        $at = static function () use (&$length, $random): int {
            return $random->getInt(0, $length - 1);
        };

        switch ($kind) {
            case 'cut short':
                return substr($bytes, 0, $at());
            case 'bytes changed':
                for ($i = $random->getInt(1, 8); $i > 0; $i--) {
                    $bytes[$at()] = chr($random->getInt(0, 1) === 0 ? $random->getInt(0, 255) : $random->getInt(32, 126));
                }

                return $bytes;
            case 'lines repeated':
                $lines = explode("\n", $bytes);
                $from = $random->getInt(0, count($lines) - 1);
                $piece = array_slice($lines, $from, $random->getInt(1, 5));
                array_splice($lines, $random->getInt(0, count($lines)), 0, array_merge(...array_fill(0, $random->getInt(1, 40), $piece)));

                return implode("\n", $lines);
            case 'a tag taken out':
                preg_match_all('/<[^<>]*>/', $bytes, $tags, PREG_OFFSET_CAPTURE);

                if ($tags[0] === []) {
                    return $bytes;
                }

                [$tag, $offset] = $tags[0][$random->getInt(0, count($tags[0]) - 1)];

                return substr_replace($bytes, '', $offset, strlen($tag));
            case 'tags left open':
                for ($i = $random->getInt(1, 6); $i > 0; $i--) {
                    $close = strpos($bytes, $random->getInt(0, 1) === 0 ? '>' : '"', $at());
                    $bytes = $close === false ? $bytes : substr_replace($bytes, '', $close, 1);
                    $length = strlen($bytes);
                }

                return $bytes;
            default:
                $pieces = ['<', '>', '"', '</STMTTRN>', '<STMTTRN>', '<!--', '<![CDATA[', '&#0;', '&#x110000;', "\0", "\r", ',', ';', "\xFF\xFE", str_repeat('9', 400), str_repeat("\n", 300), str_repeat(' ', 3000), str_repeat('<A>', 500), str_repeat(',', 300)];

                return substr_replace($bytes, $pieces[$random->getInt(0, count($pieces) - 1)], $at(), 0);
        }
    }

    /** @return array<string, array{string, string, string|null}> what the file begins with, what fills it, and the refusal; null when the columns are asked */
    public static function floods(): array
    {
        $ofx = '<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKACCTFROM><ACCTID>12345678</BANKACCTFROM><BANKTRANLIST>';

        return [
            'tags nobody knows' => [$ofx, '<A>', StatementRefusal::CUT_SHORT],
            'groups' => [$ofx, '<BAL>', StatementRefusal::TOO_COMPLEX],
            'lines' => [$ofx, '<STMTTRN>', StatementRefusal::TOO_MANY_LINES],
            'tags that never end' => [$ofx, '<', StatementRefusal::CUT_SHORT],
            'comments that never end' => [$ofx, '<!--', StatementRefusal::CUT_SHORT],
            'one value of blank lines' => [$ofx.'<STMTTRN><MEMO>x', "\n", StatementRefusal::CUT_SHORT],
            'escapes' => [$ofx.'<STMTTRN><MEMO>', '&amp;', StatementRefusal::CUT_SHORT],
            'small cells' => ['', 'ab,', StatementRefusal::TOO_COMPLEX],
            'quotes' => ["Date,Description,Amount\n", '"', null],
            'one long cell of blanks' => ["Date,Description,Amount\n10/13/2026", ' ', null],
            'rows' => ["Date,Description,Amount\n", "1/13/27,b,1\n", StatementRefusal::TOO_MANY_LINES],
        ];
    }

    #[DataProvider('floods')]
    public function test_five_megabytes_of_one_thing_end_in_time(string $begins, string $piece, ?string $reason): void
    {
        $bytes = substr($begins.str_repeat($piece, intdiv(5 * 1024 * 1024, strlen($piece))), 0, 5 * 1024 * 1024 - 8);

        if (str_ends_with($bytes, ' ')) {
            $bytes .= 'x,a,5.00';
        }

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $started = hrtime(true);
        $result = self::reading($bytes);

        $this->assertLessThan(self::SECONDS_FOR_FIVE_MEGABYTES, (hrtime(true) - $started) / 1e9);
        $this->assertLessThan(self::MEMORY_FOR_FIVE_MEGABYTES, memory_get_peak_usage() - $before);

        if ($reason === null) {
            $this->assertInstanceOf(StatementFile::class, $result);
            $this->assertTrue($result->needsAnswers());
        } else {
            $this->assertInstanceOf(StatementRefusal::class, $result);
            $this->assertSame($reason, $result->reason);
        }
    }

    public function test_the_largest_statement_that_is_allowed_is_read(): void
    {
        $ofx = '<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKACCTFROM><ACCTID>12345678</BANKACCTFROM><BANKTRANLIST>';
        $csv = "Date,Description,Check No.,Money out,Money in,Balance\n";

        for ($i = 1; $i <= 20000; $i++) {
            $day = sprintf('%02d', $i % 28 + 1);
            $ofx .= "<STMTTRN>\n<TRNTYPE>DEBIT\n<DTPOSTED>202708{$day}120000[0:GMT]\n<TRNAMT>-{$i}.55\n<FITID>N-{$i}\n<CHECKNUM>{$i}\n<NAME>Payment {$i} to a shop with a long name &amp; more\n<MEMO>Words that go with payment {$i}\n</STMTTRN>\n";
            $csv .= "08/{$day}/2027,\"Payment {$i} to a shop, with a long name\",{$i},{$i}.55,,12345.67\n";
        }

        foreach ([$ofx.'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>', $csv] as $bytes) {
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $started = hrtime(true);
            $lines = $this->read($bytes)->statements[0]->lines;

            $this->assertLessThan(self::SECONDS_FOR_FIVE_MEGABYTES, (hrtime(true) - $started) / 1e9);
            $this->assertLessThan(self::MEMORY_FOR_FIVE_MEGABYTES, memory_get_peak_usage() - $before);
            $this->assertCount(20000, $lines);
            $this->assertSame([20000, -2000055, '20000'], [$lines[19999]->number, $lines[19999]->amountMinor, $lines[19999]->checkNumber]);
        }
    }
}
