<?php

namespace Tests\Unit\Money;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use Anvil\Core\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading what a person types (or a bank's file holds) as an exact amount.
 */
class AmountParserTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function readable(): array
    {
        return [
            'plain' => ['12.50', '12.50'],
            'whole' => ['12', '12.00'],
            'one digit after the point' => ['12.5', '12.50'],
            'a point and nothing after it' => ['12.', '12.00'],
            'only cents' => ['.5', '0.50'],
            'spaces around' => ['  12.50 ', '12.50'],
            'a dollar sign' => ['$1,234.56', '1234.56'],
            'a code in front' => ['USD 1,234.56', '1234.56'],
            'a code behind' => ['1,234.56 usd', '1234.56'],
            'US$' => ['US$5', '5.00'],
            'a minus' => ['-12.50', '-12.50'],
            'the true minus sign' => ["\u{2212}12.50", '-12.50'],
            'an en dash' => ["\u{2013}12.50", '-12.50'],
            'a plus' => ['+12.50', '12.50'],
            'parentheses' => ['(12.50)', '-12.50'],
            'parentheses and a symbol' => ['($1,284.37)', '-1284.37'],
            'a minus after the symbol' => ['$-12.50', '-12.50'],
            'a minus at the end' => ['12.50-', '-12.50'],
            'CR' => ['12.50 CR', '12.50'],
            'DR' => ['12.50 DR', '-12.50'],
            'DR in lower case with a point' => ['12.50dr.', '-12.50'],
            'thousands separators' => ['1,234,567.89', '1234567.89'],
            'a thousand with no cents' => ['1,234', '1234.00'],
            'spaces between groups' => ['1 234 567.89', '1234567.89'],
            'a non-breaking space between groups' => ["1\u{00A0}234.50", '1234.50'],
            'a decimal comma' => ['12,50', '12.50'],
            'a decimal comma with one digit' => ['12,5', '12.50'],
            'points for thousands and a decimal comma' => ['1.234,56', '1234.56'],
            'a euro sign' => ['€12', '12.00'],
            'zero' => ['0', '0.00'],
            'just under a trillion' => ['999,999,999,999.99', '999999999999.99'],
        ];
    }

    #[DataProvider('readable')]
    public function test_what_people_and_banks_write_is_read_exactly(string $text, string $amount): void
    {
        $this->assertSame($amount, AmountParser::parse($text)->toPlainString());
        $this->assertTrue(AmountParser::isAmount($text));
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'nothing' => ['', 'There is no amount.'],
            'only spaces' => ['   ', 'There is no amount.'],
            'a word' => ['twelve', '"twelve" is not an amount.'],
            'letters after the number' => ['12.50abc', '"12.50abc" is not an amount.'],
            'two points' => ['1.2.3', '"1.2.3" is not an amount.'],
            'a thousands separator in the wrong place' => ['1,23,456.00', '"1,23,456.00" is not an amount.'],
            'a thousands separator after the point' => ['1.234,5,6', '"1.234,5,6" is not an amount.'],
            'only a sign' => ['-', '"-" is not an amount.'],
            'only a symbol' => ['$', '"$" is not an amount.'],
            'a fraction of a cent' => ['12.345', '"12.345" has more than 2 digits after the decimal point.'],
            'a fraction of a cent with a symbol' => ['$0.001', '"$0.001" has more than 2 digits after the decimal point.'],
            'two signs' => ['(-12.50)', '"(-12.50)" has more than one sign, so it is not clear whether it is plus or minus.'],
            'a sign and DR' => ['-12.50 DR', '"-12.50 DR" has more than one sign, so it is not clear whether it is plus or minus.'],
            'a minus at both ends' => ['-12.50-', '"-12.50-" has more than one sign, so it is not clear whether it is plus or minus.'],
            'a trillion' => ['1000000000000', '"1000000000000" is too large. Amounts must be under $1,000,000,000,000.'],
            'a trillion, minus' => ['-1,000,000,000,000.00', '"-1,000,000,000,000.00" is too large. Amounts must be under $1,000,000,000,000.'],
            'an exponent' => ['1e3', '"1e3" is not an amount.'],
            'a float written by a program' => ['1.0E+25', '"1.0E+25" is not an amount.'],
        ];
    }

    #[DataProvider('refused')]
    public function test_what_does_not_fit_is_refused_with_a_plain_reason(string $text, string $reason): void
    {
        $this->assertFalse(AmountParser::isAmount($text));

        try {
            AmountParser::parse($text);
            $this->fail("\"{$text}\" should have been refused.");
        } catch (AmountException $e) {
            $this->assertSame($reason, $e->getMessage());
        }
    }

    public function test_a_stated_decimal_mark_decides_what_a_comma_means(): void
    {
        $this->assertSame('1234.00', AmountParser::parse('1,234', '.')->toPlainString());
        $this->assertSame('1.23', AmountParser::parse('1,23', ',')->toPlainString());
        $this->assertSame('1234.56', AmountParser::parse('1.234,56', ',')->toPlainString());
        $this->assertSame('1234.00', AmountParser::parse('1.234', ',')->toPlainString());

        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('The decimal mark must be "." or ",".');
        AmountParser::parse('1', ';');
    }

    public function test_currencies_with_other_numbers_of_digits(): void
    {
        $yen = Currency::of('JPY');
        $dinar = Currency::of('KWD');

        $this->assertSame(1234, AmountParser::parse('¥1,234', null, $yen)->minor());
        $this->assertSame(-500, AmountParser::parse('JPY -500', null, $yen)->minor());
        $this->assertSame(1234567, AmountParser::parse('KWD 1,234.567', null, $dinar)->minor());
        $this->assertSame(1500, AmountParser::parse('1.5', null, $dinar)->minor());
        $this->assertFalse(AmountParser::isAmount('12.5', null, $yen));
        $this->assertFalse(AmountParser::isAmount('1.2345', null, $dinar));

        try {
            AmountParser::parse('12.5', null, $yen);
            $this->fail('A fraction of a yen should be refused.');
        } catch (AmountException $e) {
            $this->assertSame('"12.5" has more than 0 digits after the decimal point.', $e->getMessage());
        }
    }

    public function test_a_currency_shown_by_its_code_is_read_with_it(): void
    {
        $francs = Currency::of('CHF');

        $this->assertSame('-12.50', AmountParser::parse('CHF -12.50', null, $francs)->toPlainString());
        $this->assertSame('12.50', AmountParser::parse('12.50 CHF', null, $francs)->toPlainString());
        $this->assertSame('CHF', AmountParser::parse('1', null, $francs)->currency()->code);
    }
}
