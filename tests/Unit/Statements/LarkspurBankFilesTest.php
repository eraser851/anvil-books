<?php

namespace Tests\Unit\Statements;

use Anvil\Platform\Statements\AccountStatement;
use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\CsvReading;
use Anvil\Platform\Statements\Csv\DateFormat;
use Anvil\Platform\Statements\StatementLine;
use Anvil\Platform\Statements\StatementRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bank fixture's statement files (tests/Support/LarkspurBank/files), each
 * read and set against what expected.json says of it, which was worked out by a
 * script that uses no class of this repository.
 */
class LarkspurBankFilesTest extends TestCase
{
    use ReadsStatementSamples;

    private const FIXTURE = __DIR__.'/../../Support/LarkspurBank/';

    /** The fixture's reasons that are the reader's to give, and its own name for each. */
    private const REASONS = [
        'file_is_a_pdf' => StatementRefusal::PDF,
        'file_is_a_web_page' => StatementRefusal::WEB_PAGE,
        'file_sign_on_error' => StatementRefusal::SIGN_ON_ERROR,
        'file_investments_only' => StatementRefusal::INVESTMENT_ONLY,
        'amount_not_read' => StatementRefusal::AMOUNT_NOT_READ,
    ];

    /** The fixture's reasons about a file that the application gives, once it has what the reader read. */
    private const THE_CALLERS = ['file_other_currency'];

    /** The answers to the two files whose dates read both ways, as the story gives them. */
    private const DATE_ORDERS = [
        'checking-aug-a.csv' => DateFormat::MonthDayYear,
        'checking-sep.csv' => DateFormat::DayMonthYear,
    ];

    /** @return array<string, array<string, mixed>> */
    private static function expected(): array
    {
        return json_decode((string) file_get_contents(self::FIXTURE.'expected.json'), true, 512, JSON_THROW_ON_ERROR)['files'];
    }

    private static function file(string $name): string
    {
        return (string) file_get_contents(self::FIXTURE.'files/'.$name);
    }

    /** @return array<string, array{string}> */
    public static function files(): array
    {
        $names = array_map(basename(...), glob(self::FIXTURE.'files/*') ?: []);

        return array_combine($names, array_map(static fn (string $name): array => [$name], $names));
    }

    public function test_every_file_and_every_reason_is_known(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(self::expected()), array_keys(self::files()));
        $this->assertCount(14, self::files());
        $this->assertEqualsCanonicalizing([...array_keys(self::REASONS), ...self::THE_CALLERS], array_values(array_filter(array_column(self::expected(), 'refused'))));
    }

    #[DataProvider('files')]
    public function test_a_file_reads_as_the_fixture_says(string $name): void
    {
        $expected = self::expected()[$name];

        if (isset(self::REASONS[$expected['refused'] ?? ''])) {
            $refusal = $this->refusal(self::file($name), self::REASONS[$expected['refused']]);
            $this->assertSame($expected['file_line'], $refusal->fileLine);

            return;
        }

        $file = $this->read(self::file($name));

        if ($expected['refused'] !== null) {
            // Read, with the currency for the caller to refuse.
            $this->assertContains($expected['refused'], self::THE_CALLERS);
            $this->assertSame('CAD', $file->statements[0]->currency);

            return;
        }

        $this->assertSame([$expected['format'], $expected['encoding']], [$file->format, $file->encoding]);

        if ($file->csv !== null) {
            $this->assertSame($expected['headings'], $file->csv->columns->headings);
            $this->assertSame($expected['form'], 'separated by '.[',' => 'comma', ';' => 'semicolon'][$file->csv->delimiter]);
            $this->assertSame($expected['date_order_asked'] ? [CsvReading::DATE_ORDER] : [], $file->csv->asks);

            if ($file->needsAnswers()) {
                $this->assertSame([], $file->statements);
                $file = $this->read(self::file($name), CsvAnswers::fromArray(['date_format' => self::DATE_ORDERS[$name]->value] + $file->csv->columns->toArray()));
            }
        } else {
            $this->assertSame($expected['form'], $file->version === '102' ? 'tags (OFX 1.x)' : 'XML (OFX 2.x)');
        }

        $this->assertCount(1, $file->statements);
        $statement = $file->statements[0];

        $this->assertSame($expected['signs_look_reversed'], $statement->signsLookReversed);
        $this->assertSame([$expected['bank_balance'], $expected['bank_balance_date']], [$statement->balanceMinor, $statement->balanceDate]);
        $this->assertSame($expected['last_four'], $statement->account?->lastFour());
        $this->assertSame($expected['account_key_text'], $statement->account === null ? null : implode('|', array_filter([$statement->kind, $statement->account->bankId, $statement->account->number, $statement->account->type])));

        $first = $file->csv === null ? null : $file->csv->headingLine + 1;
        $this->assertSame(
            array_map(static fn (array $line): array => [$line['line'], $line['date'], $line['amount'], $line['description'], $line['memo'], $line['check_number'], $line['fitid'], $line['type']], $expected['lines']),
            array_map(static fn (StatementLine $line): array => [$line->number, $line->date, $line->amountMinor, $line->description, $line->memo, $line->checkNumber, $line->bankId, $line->type], $statement->lines),
        );
        $this->assertSame($expected['total'], array_sum(array_map(static fn (StatementLine $line): int => $line->amountMinor, $statement->lines)));

        foreach ($file->csv === null ? [] : $statement->lines as $index => $line) {
            $this->assertSame($first + $index, $line->fileLine);
        }
    }

    public function test_the_cases_the_fixture_was_written_for(): void
    {
        // Windows-1252, and the September file's two characters that are not ASCII.
        $asked = $this->read(self::file('checking-sep.csv'));
        $dayFirst = CsvAnswers::fromArray(['date_format' => DateFormat::DayMonthYear->value] + $asked->csv->columns->toArray());
        $lines = $this->read(self::file('checking-sep.csv'), $dayFirst)->statements[0]->lines;
        $this->assertSame(["CHECK N\u{00BA} 1207", "CUSTOMER\u{2019}S CHECK RETURNED 7719"], [$lines[0]->description, $lines[1]->description]);

        // The answers for September's headings are not used for August's.
        $this->assertFalse($this->read(self::file('checking-aug-b.csv'), $dayFirst)->csv->answered);

        // One id on two amounts: both lines, both with the id as written.
        $reused = $this->read(self::file('reused-id.ofx'))->statements[0]->lines;
        $this->assertSame([['NSB-20270824-01', -2140], ['NSB-20270824-01', -1260]], array_map(static fn (StatementLine $line): array => [$line->bankId, $line->amountMinor], $reused));

        // The kind and the account of the card's file, which the caller sets against the account it was given for.
        $card = $this->read(self::file('refused-other-account.ofx'))->statements[0];
        $this->assertSame([AccountStatement::CARD, '9900110022332216'], [$card->kind, $card->account->number]);

        $this->assertSame('12.345', $this->refusal(self::file('refused-amount-on-line-4.csv'), StatementRefusal::AMOUNT_NOT_READ)->text);
    }
}
