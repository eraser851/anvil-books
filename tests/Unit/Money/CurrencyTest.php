<?php

namespace Tests\Unit\Money;

use Anvil\Core\AmountException;
use Anvil\Core\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A currency's code, its digits after the decimal point and its symbol.
 */
class CurrencyTest extends TestCase
{
    /** @return array<string, array{string, int, string}> */
    public static function currencies(): array
    {
        return [
            'US dollars' => ['USD', 2, '$'],
            'lower case is read as upper' => ['usd', 2, '$'],
            'euros' => ['EUR', 2, '€'],
            'pounds' => ['GBP', 2, '£'],
            'yen: no digits' => ['JPY', 0, '¥'],
            'won: no digits, no symbol' => ['KRW', 0, 'KRW '],
            'Kuwaiti dinars: three digits' => ['KWD', 3, 'KWD '],
            'Swiss francs: not listed, so two digits and the code' => ['CHF', 2, 'CHF '],
        ];
    }

    #[DataProvider('currencies')]
    public function test_digits_and_symbols(string $code, int $digits, string $symbol): void
    {
        $currency = Currency::of($code);

        $this->assertSame(strtoupper($code), $currency->code);
        $this->assertSame($digits, $currency->digits);
        $this->assertSame($symbol, $currency->symbol);
        $this->assertSame(trim($symbol), $currency->shortSymbol());
    }

    /** @return array<string, array{string}> */
    public static function notCodes(): array
    {
        return [
            'empty' => [''],
            'two letters' => ['US'],
            'four letters' => ['USDT'],
            'digits' => ['840'],
            'a symbol' => ['$'],
        ];
    }

    #[DataProvider('notCodes')]
    public function test_what_is_not_a_three_letter_code_is_refused(string $code): void
    {
        $this->assertFalse(Currency::isCode($code));

        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('is not a three-letter currency code');

        Currency::of($code);
    }

    public function test_two_currencies_are_the_same_when_their_codes_are(): void
    {
        $this->assertTrue(Currency::of('usd')->equals(Currency::of('USD')));
        $this->assertFalse(Currency::of('USD')->equals(Currency::of('CAD')));
    }
}
