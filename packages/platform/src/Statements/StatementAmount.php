<?php

namespace Anvil\Platform\Statements;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use Anvil\Core\Currency;

/**
 * An amount in a statement file, as a whole number of the currency's smallest
 * unit. The reading is AmountParser's; here are the limits a file needs: a cell
 * too long to be an amount is not tried, and an OFX amount that could be read
 * two ways is not read.
 *
 * @internal
 */
final class StatementAmount
{
    /** Longer than any amount, in bytes. It also keeps every pattern off a cell of megabytes. */
    private const LONGEST = 60;

    /**
     * An amount in a table's cell.
     *
     * @param  string  $decimalMark  "." or ",": with ".", "12.345" is refused in a currency of two digits, never read as thousands
     * @return int|null null when it is no amount
     */
    public static function inTable(string $text, string $decimalMark, Currency $currency): ?int
    {
        return self::parse($text, $decimalMark, $currency);
    }

    /**
     * An OFX amount. OFX allows a point or a comma for the decimal mark and no
     * separator for thousands, but banks write "-1,234.56". So the last mark is
     * the decimal one, and a lone comma with three digits after it ("1,234")
     * could be either: it is not read.
     */
    public static function inOfx(string $text, Currency $currency): ?int
    {
        return preg_match('/^[^.,]*,\d{3}(?!\d)[^.,]*$/', substr($text, 0, self::LONGEST + 1)) === 1
            ? null
            : self::parse($text, null, $currency);
    }

    /** Whether a cell holds an amount by either decimal mark. */
    public static function isAmount(string $text, Currency $currency): bool
    {
        return preg_match('/\d/', substr($text, 0, self::LONGEST + 1)) === 1
            && (self::parse($text, '.', $currency) !== null || self::parse($text, ',', $currency) !== null);
    }

    private static function parse(string $text, ?string $decimalMark, Currency $currency): ?int
    {
        if (strlen($text) > self::LONGEST) {
            return null;
        }

        try {
            return AmountParser::parse($text, $decimalMark, $currency)->minor();
        } catch (AmountException) {
            return null;
        }
    }
}
