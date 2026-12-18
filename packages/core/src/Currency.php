<?php

namespace Anvil\Core;

use Closure;
use Throwable;

/**
 * A currency: its three-letter code, how many digits it has after the decimal
 * point (its minor-unit exponent: 2 for US dollars, 0 for yen, 3 for Kuwaiti
 * dinars), and the symbol shown before an amount.
 *
 * An install keeps one currency, chosen at setup and never changed or
 * converted. Amounts are stored as whole numbers of the smallest unit (cents
 * for US dollars), so the number of digits is what turns a stored number back
 * into an amount (see Money).
 *
 * The rule for digits: the currencies listed in DIGITS use the number given
 * there (ISO 4217's minor units for them); every other three-letter code uses
 * two. A currency without a symbol in SYMBOLS shows its code and a space
 * ("CHF 12.50").
 *
 * Which currency is the install's is given by the product, the way the clock's
 * time zone is (currencyFrom()); without one, or with a code that is not three
 * letters, it is US dollars.
 */
final class Currency
{
    public const DEFAULT_CODE = 'USD';

    /** Digits after the decimal point, for currencies that do not use two. */
    private const DIGITS = [
        'BHD' => 3, 'CLP' => 0, 'IQD' => 3, 'ISK' => 0, 'JOD' => 3, 'JPY' => 0,
        'KRW' => 0, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'PYG' => 0, 'TND' => 3,
        'UGX' => 0, 'VND' => 0,
    ];

    /** Symbols shown before an amount. Other currencies show their code. */
    private const SYMBOLS = [
        'AUD' => '$', 'CAD' => '$', 'EUR' => '€', 'GBP' => '£', 'INR' => '₹',
        'JPY' => '¥', 'MXN' => '$', 'NZD' => '$', 'USD' => '$',
    ];

    /** @var (Closure(): ?string)|null */
    private static ?Closure $source = null;

    private function __construct(
        public readonly string $code,
        public readonly int $digits,
        public readonly string $symbol,
    ) {}

    /**
     * A currency by its three-letter code, for example "USD" (upper or lower case).
     *
     * @throws AmountException the code is not three letters
     */
    public static function of(string $code): self
    {
        $code = strtoupper(trim($code));

        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw new AmountException("\"{$code}\" is not a three-letter currency code.");
        }

        return new self($code, self::DIGITS[$code] ?? 2, self::SYMBOLS[$code] ?? $code.' ');
    }

    /** Whether a text is a currency code this class accepts. */
    public static function isCode(string $code): bool
    {
        return preg_match('/^[A-Z]{3}$/', strtoupper(trim($code))) === 1;
    }

    /**
     * Say where the install's currency code is read from. A product does this
     * once when the application starts. Null forgets the source (US dollars).
     *
     * @param  (Closure(): ?string)|null  $source
     */
    public static function currencyFrom(?Closure $source): void
    {
        self::$source = $source;
    }

    /** The install's currency, or US dollars when none is given. */
    public static function current(): self
    {
        try {
            $code = self::$source === null ? null : (self::$source)();
        } catch (Throwable) {
            // A settings file that cannot be read never stops a page.
            $code = null;
        }

        return self::of(is_string($code) && self::isCode($code) ? $code : self::DEFAULT_CODE);
    }

    /** The symbol with no trailing space, for a currency shown by its code: "CHF". */
    public function shortSymbol(): string
    {
        return trim($this->symbol);
    }

    public function equals(self $other): bool
    {
        return $this->code === $other->code;
    }
}
