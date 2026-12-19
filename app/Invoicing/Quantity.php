<?php

namespace App\Invoicing;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * A line's quantity (the invoicing plan's section E): above zero on an issued
 * line, at most 10 digits before the point and 4 after, kept in a
 * decimal(14,4) column and always handled as text through brick/math, never
 * as a float.
 *
 * The engines hand the column back differently: MySQL and MariaDB as a
 * decimal string ("2.2500"), SQLite as a number (2.25), because SQLite keeps
 * a decimal column as a number. A decimal(14,4) value has at most 14
 * significant digits, which a PHP float holds exactly enough to print back
 * the same digits, so read() gives "2.2500" on every engine.
 */
final class Quantity
{
    public const SCALE = 4;

    /** The largest quantity the column holds: 10 digits before the point, 4 after. */
    public const MAX = '9999999999.9999';

    /**
     * A stored quantity as text with four places ("2.2500"), or null.
     *
     * @throws InvalidArgumentException the value is not a number
     */
    public static function read(mixed $stored): ?string
    {
        if ($stored === null) {
            return null;
        }

        if (is_float($stored)) {
            // The shortest text that reads back as this float: the digits that were stored.
            $stored = var_export($stored, true);
        }

        return self::normalise((string) $stored);
    }

    /**
     * A quantity as a person or a file writes it ("2.25", "3") as text with
     * four places, or an exception when it is not a number of at most 10
     * digits before the point and 4 after. Zero and below zero are numbers;
     * whether they are allowed is the caller's rule.
     *
     * @throws InvalidArgumentException
     */
    public static function normalise(string $written): string
    {
        $written = trim($written);

        if (preg_match('/^-?\d{1,10}(\.\d+)?$/D', $written) !== 1) {
            throw new InvalidArgumentException("\"{$written}\" is not a quantity of at most 10 digits before the point and 4 after.");
        }

        try {
            $decimal = BigDecimal::of($written);
            // More than four places is allowed only when the extra digits are zeros ("2.250000" from a float's text).
            $scaled = $decimal->toScale(self::SCALE, RoundingMode::Unnecessary);
        } catch (MathException) {
            throw new InvalidArgumentException("\"{$written}\" has more than 4 places after the point.");
        }

        return (string) $scaled;
    }

    public static function decimal(string $quantity): BigDecimal
    {
        return BigDecimal::of(self::normalise($quantity));
    }
}
