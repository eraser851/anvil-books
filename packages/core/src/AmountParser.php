<?php

namespace Anvil\Core;

/**
 * Reads an amount written the way people and banks write them, exactly.
 *
 * Accepted:
 * - a sign in front: "-12.50", "+12.50", or the true minus "−12.50";
 * - parentheses for a minus amount: "(12.50)";
 * - a minus at the end: "12.50-";
 * - "CR" or "DR" after the number, as some statements write them: "12.50 CR"
 *   is plus, "12.50 DR" is minus;
 * - a currency symbol or code in front or behind: "$1,234.56", "USD 1,234.56";
 * - thousands separators, and spaces between groups;
 * - a decimal comma ("12,50") when the caller says the text uses one. Without
 *   a stated mark, a comma counts as the decimal mark only when it is the only
 *   comma, the last separator, and one or two digits follow it ("1.234,56",
 *   "12,5"); "1,234" is one thousand two hundred and thirty-four.
 *
 * Refused, each with a plain reason (AmountException): nothing at all, more
 * than one sign, anything that is not a number, thousands separators out of
 * place, more digits after the point than the currency has (nothing is
 * rounded: "12.345" in US dollars is refused), and an amount of a trillion or
 * more (a slip of the keyboard, and close to what a 64-bit column holds in the
 * smallest unit of a currency with three digits).
 */
final class AmountParser
{
    /** The smallest size refused as too large: one trillion. */
    public const LIMIT = '1000000000000';

    /**
     * @param  string|null  $decimalMark  "." or ",", or null to work it out from the text
     * @param  Currency|null  $currency  the install's when none is given
     *
     * @throws AmountException with a plain reason
     */
    public static function parse(string $text, ?string $decimalMark = null, ?Currency $currency = null): Money
    {
        $currency ??= Currency::current();

        if ($decimalMark !== null && $decimalMark !== '.' && $decimalMark !== ',') {
            throw new AmountException('The decimal mark must be "." or ",".');
        }

        $original = trim($text);
        $value = trim(str_replace(["\u{00A0}", "\u{202F}", "\t"], ' ', $original));

        if ($value === '') {
            throw new AmountException('There is no amount.');
        }

        $negative = false;
        $signs = 0;

        // Parentheses around the whole amount mean a minus amount.
        if (preg_match('/^\((.*)\)$/u', $value, $match) === 1) {
            $negative = true;
            $signs++;
            $value = trim($match[1]);
        }

        // "CR" and "DR" after the number.
        if (preg_match('/^(.*?[0-9.,)])\s*(CR|DR)\.?$/iu', $value, $match) === 1) {
            $negative = strtoupper($match[2]) === 'DR' ? ! $negative : $negative;
            $signs++;
            $value = trim($match[1]);
        }

        // A sign at the start, before a currency symbol.
        $minus = '(?:-|\x{2212}|\x{2013})';

        if (preg_match('/^'.$minus.'\s*(.*)$/u', $value, $match) === 1) {
            $negative = ! $negative;
            $signs++;
            $value = trim($match[1]);
        } elseif (preg_match('/^\+\s*(.*)$/u', $value, $match) === 1) {
            $signs++;
            $value = trim($match[1]);
        }

        // A currency symbol or code in front or behind.
        $symbols = array_values(array_unique(array_filter([$currency->shortSymbol(), $currency->code, 'US$', '$', '€', '£'])));
        usort($symbols, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $quoted = implode('|', array_map(static fn (string $symbol): string => preg_quote($symbol, '/'), $symbols));
        $value = trim((string) preg_replace('/^(?:'.$quoted.')\s*/iu', '', $value));
        $value = trim((string) preg_replace('/\s*(?:'.$quoted.')$/iu', '', $value));

        // A sign after the symbol ("$-12.50") or at the end ("12.50-").
        if (preg_match('/^'.$minus.'\s*(.*)$/u', $value, $match) === 1) {
            $negative = ! $negative;
            $signs++;
            $value = trim($match[1]);
        } elseif (preg_match('/^(.*?)\s*'.$minus.'$/u', $value, $match) === 1) {
            $negative = ! $negative;
            $signs++;
            $value = trim($match[1]);
        }

        if ($signs > 1) {
            throw new AmountException("\"{$original}\" has more than one sign, so it is not clear whether it is plus or minus.");
        }

        $value = str_replace(' ', '', $value);

        if (preg_match('/^[0-9.,]*[0-9][0-9.,]*$|^[.,][0-9]+$/', $value) !== 1) {
            throw new AmountException("\"{$original}\" is not an amount.");
        }

        $number = self::withPointDecimal($value, $decimalMark, $original);

        try {
            $money = Money::of($number, $currency);
        } catch (AmountException) {
            throw new AmountException(sprintf(
                '"%s" has more than %d %s after the decimal point.',
                $original,
                $currency->digits,
                $currency->digits === 1 ? 'digit' : 'digits',
            ));
        }

        if ($money->decimal()->abs()->isGreaterThanOrEqualTo(self::LIMIT)) {
            throw new AmountException(sprintf('"%s" is too large. Amounts must be under %s1,000,000,000,000.', $original, $currency->symbol));
        }

        return $negative ? $money->negated() : $money;
    }

    /** Whether the text can be read as an amount. */
    public static function isAmount(string $text, ?string $decimalMark = null, ?Currency $currency = null): bool
    {
        try {
            self::parse($text, $decimalMark, $currency);

            return true;
        } catch (AmountException) {
            return false;
        }
    }

    /** Turn the digits and separators into a plain number with a decimal point. */
    private static function withPointDecimal(string $value, ?string $decimalMark, string $original): string
    {
        $lastPoint = strrpos($value, '.');
        $lastComma = strrpos($value, ',');

        if ($decimalMark === null) {
            if ($lastPoint !== false && $lastComma !== false) {
                $decimalMark = $lastPoint > $lastComma ? '.' : ',';
            } elseif ($lastComma !== false) {
                $after = strlen($value) - $lastComma - 1;
                $decimalMark = (substr_count($value, ',') === 1 && $after >= 1 && $after <= 2) ? ',' : '.';
            } else {
                $decimalMark = '.';
            }
        }

        $thousands = $decimalMark === '.' ? ',' : '.';

        if (substr_count($value, $decimalMark) > 1) {
            throw new AmountException("\"{$original}\" is not an amount.");
        }

        [$whole, $fraction] = str_contains($value, $decimalMark)
            ? explode($decimalMark, $value, 2)
            : [$value, ''];

        if (str_contains($fraction, $thousands)) {
            throw new AmountException("\"{$original}\" is not an amount.");
        }

        // Thousands separators must sit between groups of three digits.
        if (str_contains($whole, $thousands)) {
            $groups = explode($thousands, $whole);

            foreach ($groups as $index => $group) {
                $fits = $index === 0 ? preg_match('/^\d{1,3}$/', $group) === 1 : preg_match('/^\d{3}$/', $group) === 1;

                if (! $fits) {
                    throw new AmountException("\"{$original}\" is not an amount.");
                }
            }

            $whole = implode('', $groups);
        }

        if ($whole === '' && $fraction === '') {
            throw new AmountException("\"{$original}\" is not an amount.");
        }

        $whole = $whole === '' ? '0' : $whole;

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }
}
