<?php

namespace Tests\Unit\Statements;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\CsvReading;
use Anvil\Platform\Statements\Csv\DateFormat;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementRefusal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The CSV reader: splitting, the guess at the columns, what is asked, and the lines. */
class CsvStatementTest extends TestCase
{
    use ReadsStatementSamples;

    /** The guess of a file, with the date order filled in where the file leaves it open. */
    private static function answered(StatementFile $file, DateFormat $format = DateFormat::MonthDayYear, string $mark = '.'): CsvAnswers
    {
        return CsvAnswers::fromArray(['date_format' => $format->value, 'decimal_mark' => $mark] + $file->csv->columns->toArray());
    }

    public function test_debit_and_credit_columns(): void
    {
        $file = $this->read(self::sample('quillmoor-checking-september.csv'));
        $columns = $file->csv->columns;

        $this->assertSame([StatementFile::CSV, 'UTF-8', ','], [$file->format, $file->encoding, $file->csv->delimiter]);
        $this->assertSame([1, 0, false], [$file->csv->headingLine, $file->csv->linesAbove, $file->csv->answered]);
        $this->assertSame(['Transaction Date', 'Description', 'Memo', null, 'Debit', 'Credit', 'Balance'], [$columns->date, $columns->description, $columns->memo, $columns->amount, $columns->out, $columns->in, $columns->balance]);
        $this->assertSame([DateFormat::MonthDayYear, '09/24/2026'], [$columns->dateFormat, $file->csv->dateProof]);
        $this->assertCount(5, $file->csv->firstRows);

        $lines = $file->statements[0]->lines;
        $this->assertCount(8, $lines);
        $this->assertSame([2, '2026-09-24', -5421, 'GREENLEDGE MARKET #1711 ALDERPORT CA'], self::short($lines)[0]);
        $this->assertSame([7, '2026-10-01', 318422, 'BRASSFERN LOGISTICS PAYROLL PPD'], self::short($lines)[5]);
        $this->assertSame(['Direct deposit', 623054], [$lines[5]->memo, $lines[5]->balanceMinor]);
        $this->assertSame([429411, '2026-10-02'], [$file->statements[0]->balanceMinor, $file->statements[0]->balanceDate]);

        // The file says nothing of these.
        $this->assertSame([null, null, null, null, null], [$file->statements[0]->kind, $file->statements[0]->account, $file->statements[0]->currency, $file->statements[0]->startDate, $lines[0]->bankId]);
    }

    public function test_a_date_that_is_no_day_refuses_the_file_and_names_its_line(): void
    {
        $refusal = $this->refusal(self::sample('quillmoor-checking-october.csv'), StatementRefusal::DATE_NOT_READ);

        $this->assertSame([24, '10/32/2026'], [$refusal->fileLine, $refusal->text]);
        $this->assertSame('The date on line 24 of the file cannot be read. Nothing was read from the file.', $refusal->sentence());
        // The columns come with it, so a person can choose others.
        $this->assertSame('Transaction Date', $refusal->csv->columns->date);

        // With that day put right, the next thing is a check with no amount in either column.
        $refusal = $this->refusal(str_replace('10/32/2026', '10/12/2026', self::sample('quillmoor-checking-october.csv')), StatementRefusal::AMOUNT_NOT_READ);
        $this->assertSame(38, $refusal->fileLine);

        $file = $this->read(str_replace(['10/32/2026', '"CHECK 1043",""'], ['10/12/2026', '"CHECK 1043","20.00"'], self::sample('quillmoor-checking-october.csv')));
        $this->assertCount(47, $file->statements[0]->lines);
        $this->assertSame([-2000, '1043'], [$file->statements[0]->lines[36]->amountMinor, $file->statements[0]->lines[36]->checkNumber]);
    }

    public function test_a_card_file_that_writes_purchases_as_plus_amounts_is_left_as_written(): void
    {
        $file = $this->read(self::sample('ferncombe-card-plus-purchases.csv'));

        $this->assertSame('Trans. Date', $file->csv->columns->date);
        $this->assertSame([
            [2, '2026-10-23', 550, 'TILL *SPYGLASS TEA ALDERPORT CA'],
            [3, '2026-10-17', 1625, 'CRUMBLE BREAD #204512'],
            [4, '2026-10-12', 849, 'MORTAR AND PESTLE #3321'],
            [5, '2026-10-07', 1430, 'WAYPOINT *RIDE TUE 8AM'],
            [6, '2026-10-03', 2210, 'SEEDLING FARM MKT #412 ALDERPORT CA'],
        ], self::short($file->statements[0]->lines));
        $this->assertNull($file->statements[0]->balanceMinor);
    }

    public function test_utf_16_with_tabs(): void
    {
        $file = $this->read(self::sample('dunmarsh-utf16-tabs.csv'));

        // 10/01, 10/03 and 10/12: each reads both ways.
        $this->assertTrue($file->needsAnswers());
        $this->assertSame([[CsvReading::DATE_ORDER], [DateFormat::MonthDayYear, DateFormat::DayMonthYear]], [$file->csv->asks, $file->csv->dateFormats]);
        $this->assertSame([[], null], [$file->statements, $file->csv->columns->dateFormat]);

        $file = $this->read(self::sample('dunmarsh-utf16-tabs.csv'), self::answered($file));
        $this->assertSame(['UTF-16', "\t", true, []], [$file->encoding, $file->csv->delimiter, $file->csv->answered, $file->csv->asks]);
        $this->assertSame([4, '2026-10-12', -840, 'CAFÉ DU TARN'], self::short($file->statements[0]->lines)[2]);
    }

    public function test_lines_above_the_headings_and_a_total_below(): void
    {
        $bytes = self::sample('quillmoor-lines-above-and-totals.csv');
        $asked = $this->read($bytes);
        $this->assertSame([5, 3, ['Date', 'Description', 'Amount', 'Running Bal.']], [$asked->csv->headingLine, $asked->csv->linesAbove, $asked->csv->columns->headings]);

        // The total is no line of the statement, and it is not passed over in silence.
        $refusal = $this->refusal($bytes, StatementRefusal::DATE_NOT_READ, self::answered($asked));
        $this->assertSame([14, 'Total'], [$refusal->fileLine, $refusal->text]);

        $file = $this->read(substr($bytes, 0, (int) strpos($bytes, 'Total')), self::answered($asked));
        $this->assertSame([
            [6, '2026-10-01', 318422, 'BRASSFERN LOGISTICS PAYROLL PPD'],
            [7, '2026-10-02', -8643, 'MERCHANT MOE S #552 ALDERPORT CA'],
            [8, '2026-10-03', -4810, 'SANDBAR FUEL 57442 ALDERPORT CA'],
            // A comma, quotes and a line break inside quotes; the lines after it keep the file's own numbers.
            [9, '2026-10-04', 1200, "REFUND, \"DAMAGED\" ITEM\nORDER 7741"],
            [11, '2026-10-05', -1549, 'REELHOUSE.TEST ALDERPORT CA'],
            [12, '2026-10-06', -11207, 'Q&E POWER WEB ONLINE PMT'],
        ], self::short($file->statements[0]->lines));
        $this->assertSame([403045, '2026-10-06'], [$file->statements[0]->balanceMinor, $file->statements[0]->balanceDate]);
    }

    public function test_a_file_without_headings(): void
    {
        $file = $this->read(self::sample('quillmoor-no-headings.csv'));

        $this->assertNull($file->csv->headingLine);
        $this->assertFalse($file->csv->columns->hasHeadings);
        $this->assertSame(['Column 1', 'Column 5', 'Column 2'], [$file->csv->columns->date, $file->csv->columns->description, $file->csv->columns->amount]);
        $this->assertSame([1, '2026-10-03', -4810, 'SANDBAR FUEL 57442 ALDERPORT CA'], self::short($file->statements[0]->lines)[0]);

        // Two columns full of amounts and nothing to tell them apart.
        $asked = $this->read("10/13/2026,-5.00,SHOP,95.00\n10/14/2026,-6.00,SHOP,89.00\n");
        $this->assertSame([CsvReading::AMOUNT_COLUMN], $asked->csv->asks);
    }

    public function test_semicolons_days_first_and_a_decimal_comma_in_windows_1252(): void
    {
        $file = $this->read(self::sample('tarnbrook-semicolons-days-first.csv'));

        $this->assertSame(['Windows-1252', ';'], [$file->encoding, $file->csv->delimiter]);
        $this->assertSame([DateFormat::DayMonthYear, '13/10/2026', ','], [$file->csv->columns->dateFormat, $file->csv->dateProof, $file->csv->columns->decimalMark]);
        $this->assertSame([
            [2, '2026-10-01', -450, 'CAFÉ OLIVETTE'],
            [3, '2026-10-13', -21200, 'HÔTEL DU TARN'],
            [4, '2026-10-24', 1899, 'REMBOURSEMENT'],
        ], self::short($file->statements[0]->lines));
    }

    public function test_two_digit_years_and_a_spreadsheets_way_of_keeping_zeros(): void
    {
        $file = $this->read(self::sample('ferncombe-two-digit-years.csv'));

        $this->assertSame(DateFormat::MonthDayShortYear, $file->csv->columns->dateFormat);
        $this->assertSame('000412', $file->statements[0]->lines[0]->memo);
        $this->assertSame([4, '2026-10-20', 10000, 'PAYMENT - THANK YOU'], self::short($file->statements[0]->lines)[2]);
    }

    /** @return array<string, array{list<string>, list<DateFormat>}> */
    public static function dates(): array
    {
        return [
            'a first number above 12' => [['03/10/2026', '24/10/2026'], [DateFormat::DayMonthYear]],
            'a second number above 12' => [['03/10/2026', '10/24/2026'], [DateFormat::MonthDayYear]],
            'the year first' => [['2026-10-03', '2026-10-24'], [DateFormat::YearMonthDay]],
            'both ways' => [['03/10/2026', '04/10/2026'], [DateFormat::MonthDayYear, DateFormat::DayMonthYear]],
            'both ways, two-digit years' => [['3/10/26', '4/10/26'], [DateFormat::MonthDayShortYear, DateFormat::DayMonthShortYear]],
            'the same day both ways' => [['09/09/2026'], [DateFormat::MonthDayYear, DateFormat::DayMonthYear]],
            'month names' => [['Oct 3, 2026', '24-October-2026', '1 Sept 2026'], [DateFormat::Named]],
            'a time after the date' => [['10/03/2026 12:00:00 AM', '10/24/2026 12:00:00 AM'], [DateFormat::MonthDayYear]],
            'ISO with a zone' => [['2026-10-03T00:00:00Z', '2026-10-24T23:59:59.999+05:30'], [DateFormat::YearMonthDay]],
            'compact' => [['20261003', '20261024'], [DateFormat::Compact]],
            'nothing readable' => [['soon', 'later', 'Octopus 3, 2026', '10/24/0026'], []],
        ];
    }

    /**
     * @param  list<string>  $dates
     * @param  list<DateFormat>  $formats
     */
    #[DataProvider('dates')]
    public function test_the_date_formats_that_fit(array $dates, array $formats): void
    {
        $this->assertSame($formats, DateFormat::fitting($dates));
    }

    public function test_the_decimal_mark_is_asked_when_only_thousands_or_thousandths_are_seen(): void
    {
        $bytes = "Date;Description;Amount\n10/13/2026;SHOP;1.234\n10/14/2026;SHOP;-7\n";
        $asked = $this->read($bytes);
        $this->assertSame([[CsvReading::DECIMAL_MARK], null], [$asked->csv->asks, $asked->csv->columns->decimalMark]);

        // With a comma for the mark the point parts thousands; with a point it is one digit too many.
        $this->assertSame(123400, $this->read($bytes, self::answered($asked, mark: ','))->statements[0]->lines[0]->amountMinor);
        $this->assertSame([2, '1.234'], [($refusal = $this->refusal($bytes, StatementRefusal::AMOUNT_NOT_READ, self::answered($asked)))->fileLine, $refusal->text]);

        // One amount with cents settles it for the file, and "12.345" is then refused.
        $refusal = $this->refusal("Date,Description,Amount\n10/13/2026,SHOP,12.345\n10/14/2026,SHOP,-7.50\n", StatementRefusal::AMOUNT_NOT_READ);
        $this->assertSame([2, '12.345'], [$refusal->fileLine, $refusal->text]);

        // A currency with three digits after the mark reads it.
        $this->assertSame(12345, $this->read("Date,Description,Amount\n10/13/2026,SHOP,12.345\n10/14/2026,SHOP,-7.50\n", currency: 'KWD')->statements[0]->lines[0]->amountMinor);
    }

    public function test_money_out_and_money_in(): void
    {
        $read = fn (string $rows): array => array_map(static fn ($line): int => $line->amountMinor, $this->read("Date,Description,Debit,Credit\n".$rows)->statements[0]->lines);

        $this->assertSame([-500, 600], $read("10/13/2026,A,5.00,\n10/14/2026,B,,6.00\n"));
        $this->assertSame([-500, 600], $read("10/13/2026,A,5.00,0.00\n10/14/2026,B,0.00,6.00\n"));
        // The bank marks every amount of the column with a minus.
        $this->assertSame([-500, 600], $read("10/13/2026,A,-5.00,\n10/14/2026,B,,6.00\n"));
        // It marks one: that one came back.
        $this->assertSame([-500, 500], $read("10/13/2026,A,5.00,\n10/14/2026,B,-5.00,\n"));
        // An amount of nothing is read, and is the caller's to judge.
        $this->assertSame([0], $read("10/13/2026,A,0.00,\n"));

        $this->assertSame(3, $this->refusal("Date,Description,Debit,Credit\n10/13/2026,A,5.00,\n10/14/2026,B,5.00,6.00\n", StatementRefusal::AMOUNT_NOT_READ)->fileLine);
    }

    public function test_the_statements_balance_is_the_one_on_the_last_line_by_date(): void
    {
        $balance = function (string $rows): array {
            $statement = $this->read("Date,Description,Amount,Balance\n".$rows)->statements[0];

            return [$statement->balanceMinor, $statement->balanceDate];
        };

        $this->assertSame([7000, '2026-10-14'], $balance("10/13/2026,A,-10.00,90.00\n10/14/2026,B,-10.00,80.00\n10/14/2026,C,-10.00,70.00\n"));
        $this->assertSame([7000, '2026-10-14'], $balance("10/14/2026,C,-10.00,70.00\n10/14/2026,B,-10.00,80.00\n10/13/2026,A,-10.00,90.00\n"));
        // One day only: the running balance shows which way the file goes.
        $this->assertSame([7000, '2026-10-14'], $balance("10/14/2026,B,-10.00,80.00\n10/14/2026,C,-10.00,70.00\n"));
        $this->assertSame([7000, '2026-10-14'], $balance("10/14/2026,C,-10.00,70.00\n10/14/2026,B,-10.00,80.00\n"));
        // Neither shows it, so none is offered.
        $this->assertSame([null, null], $balance("10/14/2026,C,-10.00,70.00\n10/14/2026,B,-10.00,55.00\n"));

        $file = $this->read("Date,Description,Amount,Balance\n10/13/2026,A,-10.00,n/a\n");
        $this->assertSame([[StatementFile::BALANCES_NOT_READ => 1], null], [$file->leftOut, $file->statements[0]->balanceMinor]);
    }

    public function test_kept_answers_are_used_only_under_the_same_headings(): void
    {
        $asked = $this->read("Date,Description,Amount\n10/01/2026,SHOP,-5.00\n");
        $answers = CsvAnswers::fromArray(json_decode((string) json_encode(self::answered($asked, DateFormat::DayMonthYear)->toArray()), true));

        $same = $this->read("DATE,Description , amount\n10/01/2026,SHOP,-5.00\n", $answers);
        $this->assertSame([true, '2026-01-10', 'DATE'], [$same->csv->answered, $same->statements[0]->lines[0]->date, $same->csv->columns->date]);

        foreach (["Date,Amount,Description\n10/01/2026,-5.00,SHOP\n", "Date,Description,Amount,Balance\n10/01/2026,SHOP,-5.00,1.00\n"] as $other) {
            $file = $this->read($other, $answers);
            $this->assertSame([false, [CsvReading::DATE_ORDER]], [$file->csv->answered, $file->csv->asks]);
        }

        // Answers with something still open are not answers.
        $this->assertTrue($this->read("Date,Description,Amount\n10/01/2026,SHOP,-5.00\n", $asked->csv->columns)->needsAnswers());
    }

    public function test_answers_that_make_no_sense_are_a_callers_fault(): void
    {
        foreach ([['date' => 'Nowhere'], ['decimal_mark' => ';'], ['date_format' => 'Backwards'], ['out' => 'Date'], ['headings' => 'Date'], ['memo' => 5]] as $wrong) {
            try {
                CsvAnswers::fromArray($wrong + ['headings' => ['Date', 'Description', 'Amount'], 'date' => 'Date', 'amount' => 'Amount']);
                $this->fail('Taken: '.json_encode($wrong));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_tables_that_cannot_be_told_apart_or_are_no_statement(): void
    {
        $this->assertSame(3, $this->refusal("Date,Description,Amount\n10/13/2026,A,-5.00\n10/14/2026,SMITH, J,-5.00\n", StatementRefusal::TOO_MANY_CELLS)->fileLine);
        $this->assertSame(3, $this->refusal("Date,Description,Amount\n10/13/2026,A,-5.00\n10/14/2026,\"B,-5.00\n10/15/2026,C,-5.00\n", StatementRefusal::QUOTE_NOT_CLOSED)->fileLine);
        $this->refusal("Date,Description,Amount\n", StatementRefusal::NO_LINES);
        $this->refusal("Name,Town\nA,B\nC,D\n", StatementRefusal::NOT_A_STATEMENT);
        $this->refusal('Just some words.', StatementRefusal::NOT_A_STATEMENT);
        $this->refusal("<?xml version=\"1.0\"?>\n<note>10/13/2026,5.00</note>", StatementRefusal::NOT_A_STATEMENT);

        // Separators at the end of every row, and a row of nothing else, are no harm.
        $this->assertCount(2, $this->read("Date,Description,Amount\n10/13/2026,A,-5.00,,\n,,,,\n10/14/2026,B,-5.00,,\n")->statements[0]->lines);
    }

    public function test_a_line_with_a_date_and_an_amount_is_never_taken_for_one_above_the_table(): void
    {
        // Were the first row passed over as a title, a payment would be lost.
        $bytes = "10/13/2026,A,-5.00\nDate,Description,Amount\n10/14/2026,B,-5.00\n";
        $asked = $this->read($bytes);
        $this->assertSame([null, 0, [CsvReading::AMOUNT_COLUMN]], [$asked->csv->headingLine, $asked->csv->linesAbove, $asked->csv->asks]);

        // With the amount column answered, the row of headings is what cannot be read.
        $answers = CsvAnswers::fromArray(['amount' => 'Column 3'] + $asked->csv->columns->toArray());
        $this->assertSame(2, $this->refusal($bytes, StatementRefusal::DATE_NOT_READ, $answers)->fileLine);
    }
}
