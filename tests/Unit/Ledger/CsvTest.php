<?php

namespace Tests\Unit\Ledger;

use Anvil\Core\Money;
use App\Csv\CsvException;
use App\Csv\CsvReader;
use App\Csv\CsvTable;
use App\Csv\CsvWriter;
use PHPUnit\Framework\TestCase;

/**
 * The CSV files the books write (reports, the chart) and read (the chart,
 * opening balances): UTF-8 with a byte order mark, CRLF, quoted where needed,
 * amounts as plain numbers, and text that a spreadsheet would run as a
 * formula guarded with an apostrophe; read back from what spreadsheets save.
 */
class CsvTest extends TestCase
{
    public function test_the_writer_quotes_guards_formulas_and_writes_plain_amounts(): void
    {
        $csv = (new CsvWriter(['Account', 'Memo', 'Amount', 'Line']))
            ->row(['Checking', '=HYPERLINK("x")', Money::ofMinor(-128457), 3])
            ->row(['Owner\'s draws, monthly', "Two\nlines", Money::ofMinor(500), null])
            ->row(['+1 sign', '@sum', Money::zero(), '-dash']);

        $this->assertSame(3, $csv->count());
        $this->assertSame(
            "\xEF\xBB\xBFAccount,Memo,Amount,Line\r\n"
            ."Checking,\"'=HYPERLINK(\"\"x\"\")\",-1284.57,3\r\n"
            ."\"Owner's draws, monthly\",\"Two\nlines\",5.00,\r\n"
            ."'+1 sign,'@sum,0.00,'-dash\r\n",
            $csv->contents(),
        );
    }

    public function test_the_reader_takes_what_spreadsheets_save(): void
    {
        $reader = new CsvReader;

        // Its own output reads back, guards taken off.
        $written = (new CsvWriter(['a', 'b']))->row(['=1+1', 'x, "y"'])->contents();
        $this->assertSame([1 => ['a', 'b'], 2 => ['=1+1', 'x, "y"']], $reader->read($written));

        // Semicolons, blank rows skipped (row numbers kept), ="0012" cells, Windows-1252.
        $this->assertSame([1 => ['code', 'name'], 3 => ['0012', "Caf\u{e9}"]], $reader->read("code;name\n\n=\"0012\";Caf\xE9\n"));

        // UTF-16 with its byte order mark, tab separated.
        $this->assertSame([1 => ['a', 'b'], 2 => ['1', '2']], $reader->read("\xFF\xFE".mb_convert_encoding("a\tb\r\n1\t2\r\n", 'UTF-16LE', 'UTF-8')));

        $this->expectException(CsvException::class);
        $reader->read('');
    }

    public function test_a_table_names_its_columns_and_says_which_are_missing(): void
    {
        $known = ['code' => ['code', 'account code'], 'name' => ['name', 'account name'], 'note' => ['note']];
        $table = CsvTable::read("Account Code,Account Name\r\n1010,Checking\r\n", $known, ['code', 'name']);
        $this->assertSame(['code', 'name'], $table->columns);
        $this->assertSame([2 => ['code' => '1010', 'name' => 'Checking']], $table->rows);

        try {
            CsvTable::read("Code,Amount\r\n1010,5\r\n", $known, ['code', 'name']);
            $this->fail('A file without a needed column was read.');
        } catch (CsvException $missing) {
            $this->assertStringContainsString('name', $missing->getMessage());
        }
    }
}
