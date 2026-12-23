<?php

namespace Tests\Unit\Statements;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\ReadLimits;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementLine;
use Anvil\Platform\Statements\StatementReader;
use Anvil\Platform\Statements\StatementRefusal;

/**
 * The samples in tests/Support/Statements/files, read with the limits bank
 * import will use. Every bank, shop, person and number in them is invented.
 */
trait ReadsStatementSamples
{
    private const SAMPLES = __DIR__.'/../../Support/Statements/files/';

    private static function sample(string $name): string
    {
        return (string) file_get_contents(self::SAMPLES.$name);
    }

    private static function reading(string $bytes, ?CsvAnswers $answers = null, string $currency = 'USD', int $maxLines = 20000): StatementFile|StatementRefusal
    {
        return (new StatementReader)->read($bytes, new ReadLimits(5 * 1024 * 1024, $maxLines), $currency, $answers);
    }

    private function read(string $bytes, ?CsvAnswers $answers = null, string $currency = 'USD'): StatementFile
    {
        $result = self::reading($bytes, $answers, $currency);
        $this->assertInstanceOf(StatementFile::class, $result, $result instanceof StatementRefusal ? $result->reason.': '.$result->sentence() : '');

        return $result;
    }

    private function refusal(string $bytes, string $reason, ?CsvAnswers $answers = null): StatementRefusal
    {
        $result = self::reading($bytes, $answers);
        $this->assertInstanceOf(StatementRefusal::class, $result, "The file was read; it should be refused as {$reason}.");
        $this->assertSame($reason, $result->reason, $result->sentence());

        return $result;
    }

    /**
     * @param  list<StatementLine>  $lines
     * @return list<array{int, string, int, string}> the file's line, the date, the amount and the words
     */
    private static function short(array $lines): array
    {
        return array_map(static fn (StatementLine $line): array => [$line->fileLine, $line->date, $line->amountMinor, $line->description], $lines);
    }
}
