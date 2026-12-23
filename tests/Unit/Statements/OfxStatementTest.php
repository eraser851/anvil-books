<?php

namespace Tests\Unit\Statements;

use Anvil\Platform\Statements\AccountStatement;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementLine;
use Anvil\Platform\Statements\StatementRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The OFX and QFX reader, in the tag form and the XML form. */
class OfxStatementTest extends TestCase
{
    use ReadsStatementSamples;

    /** A whole OFX file, without a header, round these transactions. */
    private static function ofx(string $transactions, string $account = '<BANKID>1<ACCTID>12345678<ACCTTYPE>CHECKING', string $after = ''): string
    {
        return "<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>USD<BANKACCTFROM>{$account}</BANKACCTFROM>\n<BANKTRANLIST>\n{$transactions}</BANKTRANLIST>{$after}</STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>";
    }

    private static function transaction(string $date = '20261003', string $amount = '-1.00', string $rest = '<FITID>A<NAME>X'): string
    {
        return "<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>{$date}<TRNAMT>{$amount}{$rest}</STMTTRN>\n";
    }

    public function test_a_qfx_file_with_a_card_and_a_savings_account(): void
    {
        $file = $this->read(self::sample('tarnbrook-card-and-savings.qfx'));

        $this->assertSame([StatementFile::QFX, '102', 'Tarnbrook Bank', '5571', []], [$file->format, $file->version, $file->institution, $file->institutionId, $file->leftOut]);
        $this->assertFalse($file->needsAnswers());
        $this->assertCount(2, $file->statements);

        [$card, $savings] = $file->statements;

        $this->assertSame([AccountStatement::CARD, '9999000011117741', null, null, '7741', 'USD'], [$card->kind, $card->account->number, $card->account->bankId, $card->account->type, $card->account->lastFour(), $card->currency]);
        $this->assertSame(['2026-09-25', '2026-10-23', -128457, '2026-10-23'], [$card->startDate, $card->endDate, $card->balanceMinor, $card->balanceDate]);
        $this->assertCount(18, $card->lines);
        $this->assertFalse($card->signsLookReversed);
        $this->assertSame([5, '2026-10-02', -41260, '202610020355711001', 'SKYLARK AIR 0062312345678', 'DEBIT'], [$card->lines[4]->number, $card->lines[4]->date, $card->lines[4]->amountMinor, $card->lines[4]->bankId, $card->lines[4]->description, $card->lines[4]->type]);

        $this->assertSame([AccountStatement::BANK, '000123451186', '999000123', 'SAVINGS'], [$savings->kind, $savings->account->number, $savings->account->bankId, $savings->account->type]);
        $this->assertSame([19, 20], array_map(static fn (StatementLine $line): int => $line->number, $savings->lines));
        $this->assertSame(800512, $savings->balanceMinor);
    }

    public function test_an_ofx_2_xml_file(): void
    {
        $file = $this->read(self::sample('dunmarsh-checking-2.2.ofx'));
        $statement = $file->statements[0];

        $this->assertSame([StatementFile::OFX, '220', 'Dunmarsh Bank', '8810'], [$file->format, $file->version, $file->institution, $file->institutionId]);
        $this->assertSame(['0000-5566-0375', '0375'], [$statement->account->number, $statement->account->lastFour()]);
        $this->assertSame([284584, '2026-10-23'], [$statement->balanceMinor, $statement->balanceDate]);
        $this->assertSame([
            // XML's escapes are read, and the posted date is the one that counts.
            [26, '2026-10-01', 125000, 'ROOKHOPE & SONS PAYROLL'],
            // The name inside PAYEE, and a day in a zone ahead of GMT stays the day written.
            [35, '2026-10-03', -4217, 'CORNER MARKET <DOWNTOWN>'],
            // A check with no name: the bank gives no words, and none are made up.
            [42, '2026-10-07', -15000, ''],
            [49, '2026-10-12', -999, 'REELHOUSE MONTHLY'],
            // An empty name: the memo is the bank's text.
            [55, '2026-10-15', -300, 'Paper statement fee'],
            [63, '2026-10-20', -20000, 'TRANSFER TO SAV 9032'],
        ], self::short($statement->lines));
        $this->assertSame(['Direct deposit', '2051', null], [$statement->lines[0]->memo, $statement->lines[2]->checkNumber, $statement->lines[3]->bankId]);
    }

    public function test_the_quirks_of_real_banks(): void
    {
        $bytes = self::sample('hollowell-savings-quirks.ofx');

        // Three lines cannot be read, and the first of them refuses the file.
        $refusal = $this->refusal($bytes, StatementRefusal::DATE_NOT_READ);
        $this->assertSame([9, 30, '20261032'], [$refusal->number, $refusal->fileLine, $refusal->text]);
        $this->assertSame('The date of transaction 9, on line 30 of the file, cannot be read. Nothing was read from the file.', $refusal->sentence());

        $bytes = str_replace('20261032', '20261007', $bytes);
        $this->assertSame([11, null], [($refusal = $this->refusal($bytes, StatementRefusal::AMOUNT_NOT_READ))->number, $refusal->text]);

        $file = $this->read(str_replace('<DTPOSTED>20261009<FITID>', '<DTPOSTED>20261009<TRNAMT>-2.00<FITID>', $bytes));
        $lines = $file->statements[0]->lines;

        $this->assertSame(['Windows-1252', '102', 'Hollowell Health Bank'], [$file->encoding, $file->version, $file->institution]);
        $this->assertSame([
            ['2026-10-01', 4500, 'S1001', 'EMPLOYER HSA CONTRIBUTION'],
            ['2026-10-02', -123456, 'S1002', 'STILLWATER ORTHO CLINIC'],
            // Left open: the next line closes it.
            ['2026-10-03', -99, 'S1003', 'CAFÉ PHARMACY & SUPPLY'],
            // A decimal comma, and "&" that begins no escape.
            ['2026-10-04', -1250, 'S1004', 'Q&E POWER HEALTH KIOSK'],
            // One id twice, on lines alike and on lines that differ: each comes back as written.
            ['2026-10-05', -2000, 'S1005', 'VISION CENTER COPAY'],
            ['2026-10-05', -2000, 'S1005', 'VISION CENTER COPAY'],
            ['2026-10-06', -800, 'S1006', 'LAB FEE'],
            ['2026-10-07', -1500, 'S1006', 'PARKING AT CLINIC'],
        ], array_map(static fn (StatementLine $line): array => [$line->date, $line->amountMinor, $line->bankId, $line->description], array_slice($lines, 0, 8)));

        $this->assertSame('Braces, first payment', $lines[1]->memo);
        $this->assertSame(0, $lines[9]->amountMinor);
        $this->assertSame(['ONLINE PHARMACY ORDER 5521', null], [$lines[11]->description, $lines[11]->memo]);
        $this->assertSame(['', '311'], [$lines[12]->description, $lines[12]->checkNumber]);
        // The bank takes an earlier line back. It is said, not carried out.
        $this->assertSame([StatementLine::DELETE, 'S1011'], [$lines[13]->correction, $lines[13]->correctsId]);
    }

    public function test_signs_the_wrong_way_round_are_said_and_not_turned(): void
    {
        $statement = $this->read(self::sample('ferncombe-reversed-signs.qfx'))->statements[0];

        $this->assertTrue($statement->signsLookReversed);
        $this->assertSame([2210, 1430, -10000, 849], array_map(static fn (StatementLine $line): int => $line->amountMinor, $statement->lines));
        $this->assertSame(41230, $statement->balanceMinor);

        // One debit is enough; one below zero, or none at all, says nothing.
        $this->assertTrue($this->read(self::ofx(self::transaction(amount: '5.00')))->statements[0]->signsLookReversed);
        $this->assertFalse($this->read(self::ofx(self::transaction(amount: '5.00').self::transaction()))->statements[0]->signsLookReversed);
        $this->assertFalse($this->read(self::ofx(str_replace('DEBIT', 'FEE', self::transaction(amount: '5.00'))))->statements[0]->signsLookReversed);
    }

    public function test_a_statement_in_another_currency_and_a_failed_one(): void
    {
        $file = $this->read(self::sample('quillmoor-mixed-currency-and-failed.ofx'));

        $this->assertSame(['CAD', 'USD'], [$file->statements[0]->currency, $file->statements[1]->currency]);
        $this->assertSame([StatementFile::FAILED_STATEMENTS => 1], $file->leftOut);
        $this->assertSame(321, $file->statements[1]->lines[0]->amountMinor);

        // Yen have no smaller unit, and the file's own currency says so.
        $yen = $this->read(str_replace('<CURDEF>USD', '<CURDEF>JPY', self::ofx(self::transaction(amount: '-1200'))))->statements[0];
        $this->assertSame(['JPY', -1200], [$yen->currency, $yen->lines[0]->amountMinor]);

        // One line in a currency of its own.
        $line = $this->read(self::ofx(self::transaction(rest: '<FITID>A<NAME>X<CURRENCY><CURRATE>1.1<CURSYM>EUR</CURRENCY>')))->statements[0]->lines[0];
        $this->assertSame('EUR', $line->currency);

        // An amount already turned into the statement's currency is in the statement's currency.
        $line = $this->read(self::ofx(self::transaction(rest: '<FITID>A<NAME>X<ORIGCURRENCY><CURRATE>1.1<CURSYM>EUR</ORIGCURRENCY>')))->statements[0]->lines[0];
        $this->assertNull($line->currency);
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        $signOn = '<OFX><SIGNONMSGSRSV1><SONRS><STATUS><CODE>0<SEVERITY>INFO</STATUS></SONRS></SIGNONMSGSRSV1>';

        return [
            'a sign-in page saved as .ofx' => [self::sample('refused-sign-in-page.ofx'), StatementRefusal::WEB_PAGE],
            'a failed sign-on' => [self::sample('refused-sign-on-error.ofx'), StatementRefusal::SIGN_ON_ERROR],
            'an investment account' => [self::sample('refused-investment.ofx'), StatementRefusal::INVESTMENT_ONLY],
            'a header and no more' => ["OFXHEADER:100\nDATA:OFXSGML\n", StatementRefusal::NO_STATEMENT],
            'an answer with no statement' => [$signOn.'</OFX>', StatementRefusal::NO_STATEMENT],
            'the only statement failed' => [$signOn.'<BANKMSGSRSV1><STMTTRNRS><STATUS><CODE>2000<SEVERITY>ERROR</STATUS></STMTTRNRS></BANKMSGSRSV1></OFX>', StatementRefusal::STATEMENT_FAILED],
            'an answer that failed and still holds lines' => [str_replace('<STMTTRNRS>', '<STMTTRNRS><STATUS><CODE>2000<SEVERITY>ERROR</STATUS>', self::ofx(self::transaction())), StatementRefusal::DAMAGED],
            'no account number' => [self::ofx(self::transaction(), '<BANKID>1<ACCTTYPE>CHECKING'), StatementRefusal::NO_ACCOUNT_NUMBER],
            'an empty account number' => [self::ofx(self::transaction(), '<BANKID>1<ACCTID> <ACCTTYPE>CHECKING'), StatementRefusal::NO_ACCOUNT_NUMBER],
            'cut short after a whole line' => [substr(self::sample('tarnbrook-card-september.qfx'), 0, 1000), StatementRefusal::CUT_SHORT],
            'the tag that begins a line is lost' => [self::ofx(substr(self::transaction(), 9)), StatementRefusal::DAMAGED],
            'the tags between two lines are lost' => [self::ofx(str_replace("</STMTTRN>\n<STMTTRN>", '', self::transaction().self::transaction())), StatementRefusal::DAMAGED],
            'the start of a tag inside a line is lost' => [self::ofx(str_replace('<NAME>', "\nNAME>", self::transaction())), StatementRefusal::DAMAGED],
            'a tag inside a line is lost' => [self::ofx(str_replace('<NAME>', "\n", self::transaction())), StatementRefusal::DAMAGED],
            'the tags between two statements are lost' => [self::ofx(self::transaction(), after: '<BANKACCTFROM><BANKID>1<ACCTID>999</BANKACCTFROM>'), StatementRefusal::DAMAGED],
        ];
    }

    #[DataProvider('refused')]
    public function test_files_that_are_refused(string $bytes, string $reason): void
    {
        $this->refusal($bytes, $reason);
    }

    public function test_the_banks_error_code_is_given(): void
    {
        $refusal = $this->refusal(self::sample('refused-sign-on-error.ofx'), StatementRefusal::SIGN_ON_ERROR);

        $this->assertSame('15500', $refusal->text);
        $this->assertStringContainsString('(code 15500)', $refusal->sentence());
    }

    public function test_an_investment_account_and_pending_lines_beside_a_statement_are_counted(): void
    {
        $investment = '<INVSTMTMSGSRSV1><INVSTMTTRNRS><INVSTMTRS><INVTRANLIST><INVBANKTRAN>'.self::transaction().'</INVBANKTRAN></INVTRANLIST></INVSTMTRS></INVSTMTTRNRS></INVSTMTMSGSRSV1>';
        $pending = '<BANKTRANLISTP><DTASOF>20261004<STMTTRNP><TRNTYPE>DEBIT<DTTRAN>20261004<TRNAMT>-9.00<NAME>LATER</STMTTRNP></BANKTRANLISTP>';
        $file = $this->read(str_replace('</OFX>', $investment.'</OFX>', self::ofx(self::transaction(), after: $pending)));

        $this->assertCount(1, $file->statements);
        $this->assertCount(1, $file->statements[0]->lines);
        $this->assertSame([StatementFile::INVESTMENT_ACCOUNTS => 1, StatementFile::PENDING_LINES => 1], $file->leftOut);
    }

    public function test_a_month_with_nothing_in_it_is_a_statement(): void
    {
        $statement = $this->read(self::ofx('', after: '<LEDGERBAL><BALAMT>10.00<DTASOF>20261031</LEDGERBAL>'))->statements[0];

        $this->assertSame([[], 1000, '2026-10-31'], [$statement->lines, $statement->balanceMinor, $statement->balanceDate]);
    }

    public function test_a_balance_that_cannot_be_read_is_said(): void
    {
        $file = $this->read(self::ofx(self::transaction(), after: '<LEDGERBAL><BALAMT>1O.00<DTASOF>20261031</LEDGERBAL>'));

        $this->assertSame([StatementFile::BALANCES_NOT_READ => 1], $file->leftOut);
        $this->assertSame([null, null], [$file->statements[0]->balanceMinor, $file->statements[0]->balanceDate]);
    }

    public function test_groups_left_open_hide_nothing(): void
    {
        // BANKTRANLIST is never closed, so the balance would be inside it.
        $file = $this->read(str_replace('</BANKTRANLIST>', '', self::ofx(self::transaction(), after: '<LEDGERBAL><BALAMT>10.00<DTASOF>20261031</LEDGERBAL>')));
        $this->assertSame(1000, $file->statements[0]->balanceMinor);

        // A payee given as a value, text marked as text, a comment, and a "<" that begins no tag.
        $lines = $this->read(self::ofx(
            self::transaction(rest: '<FITID>A<PAYEE>CORNER SHOP')
            .self::transaction(rest: '<FITID>B<NAME><![CDATA[BAKER & SONS <LTD>]]>')
            .self::transaction(rest: '<!-- <NAME>NOT THIS --><FITID>C<NAME>A < B &#38; C &bogus;')
        ))->statements[0]->lines;
        $this->assertSame(['CORNER SHOP', 'BAKER & SONS <LTD>', 'A < B & C &bogus;'], array_map(static fn (StatementLine $line): string => $line->description, $lines));
    }

    /** @return array<string, array{string, string|null}> */
    public static function dates(): array
    {
        return [
            'a day' => ['20261003', '2026-10-03'],
            'with a time' => ['20261003120000', '2026-10-03'],
            'behind GMT' => ['20261003000000.000[-5:EST]', '2026-10-03'],
            'ahead of GMT, with a fraction' => ['20261003230000[+5.30:IST]', '2026-10-03'],
            'a zone nobody could read' => ['20261003[EST]', '2026-10-03'],
            'a time that is none' => ['20261003250000', '2026-10-03'],
            'not a real day' => ['20261032', null],
            'not a date' => ['Oct 3', null],
            'a year no statement has' => ['00261003', null],
            'too short' => ['2026100', null],
            'nothing' => ['', null],
        ];
    }

    #[DataProvider('dates')]
    public function test_a_date_is_its_first_eight_digits(string $text, ?string $day): void
    {
        $bytes = self::ofx(self::transaction($text));

        if ($day === null) {
            $this->assertSame([1, 3], [($refusal = $this->refusal($bytes, StatementRefusal::DATE_NOT_READ))->number, $refusal->fileLine]);
        } else {
            $this->assertSame($day, $this->read($bytes)->statements[0]->lines[0]->date);
        }
    }

    public function test_the_date_the_person_gave_the_bank_never_stands_in_for_the_posted_one(): void
    {
        $this->refusal(self::ofx(str_replace('<DTPOSTED>', '<DTUSER>', self::transaction())), StatementRefusal::DATE_NOT_READ);
    }

    /** @return array<string, array{string, int|null}> */
    public static function amounts(): array
    {
        return [
            'plain' => ['-12.50', -1250],
            'a plus sign' => ['+45.00', 4500],
            'no whole part' => ['-.99', -99],
            'a decimal comma' => ['-12,50', -1250],
            'thousands' => ['-1,234.56', -123456],
            'thousands the other way' => ['1.234,56', 123456],
            'a comma that could be either' => ['-1,234', null],
            'three digits after a point' => ['12.345', null],
            'words' => ['twelve', null],
            'over a trillion' => ['1000000000000.00', null],
        ];
    }

    #[DataProvider('amounts')]
    public function test_amounts(string $text, ?int $minor): void
    {
        $bytes = self::ofx(self::transaction(amount: $text));

        if ($minor === null) {
            $this->assertSame($text, $this->refusal($bytes, StatementRefusal::AMOUNT_NOT_READ)->text);
        } else {
            $this->assertSame($minor, $this->read($bytes)->statements[0]->lines[0]->amountMinor);
        }
    }
}
