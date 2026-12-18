<?php

namespace Anvil\Core;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use JsonSerializable;
use Stringable;

/**
 * An exact amount of money in one currency.
 *
 * It is a decimal number with exactly as many digits after the point as its
 * currency has (two for US dollars), held by brick/math, so no amount ever
 * passes through a floating-point number. The database keeps it as a whole
 * number of the smallest unit (minor()), a 64-bit integer that every engine
 * adds up exactly; a sum the database returns (an integer from SQLite, a
 * decimal string from MySQL and MariaDB) goes back in through ofMinor().
 *
 * Nothing is ever rounded silently: an amount with more digits after the point
 * than its currency has is refused. Where a document has to split an amount
 * (a tax or a discount over several lines), allocate() splits it into whole
 * minor units by one written rule: the largest remainder, ties to the earlier
 * share.
 *
 * The sign means what the caller says it means. In Anvil Books' ledger plus is
 * a debit and minus a credit.
 */
final class Money implements JsonSerializable, Stringable
{
    /** The true minus sign, for display ("−$86.43"). */
    public const MINUS = "\u{2212}";

    /** The largest and smallest number of minor units a 64-bit column holds. */
    private const MAX_MINOR = '9223372036854775807';

    private const MIN_MINOR = '-9223372036854775808';

    private function __construct(
        private readonly BigDecimal $value,
        private readonly Currency $currency,
    ) {}

    /** Nothing, in a currency (the install's when none is named). */
    public static function zero(?Currency $currency = null): self
    {
        return self::ofMinor(0, $currency);
    }

    /**
     * From a whole number of the smallest unit, for example 3046 cents. A
     * string may be what a database returns for a sum ("3046", or "3046.0000"
     * from a DECIMAL); it must still be a whole number.
     *
     * @throws AmountException it is not a whole number, or does not fit in 64 bits
     */
    public static function ofMinor(int|string|BigInteger $minor, ?Currency $currency = null): self
    {
        $currency ??= Currency::current();

        try {
            $whole = $minor instanceof BigInteger ? $minor : BigInteger::of(is_string($minor) ? trim($minor) : $minor);
        } catch (MathException $e) {
            throw new AmountException("\"{$minor}\" is not a whole number of the smallest unit.", 0, $e);
        }

        self::requireFits($whole);

        return new self(BigDecimal::ofUnscaledValue($whole, $currency->digits), $currency);
    }

    /**
     * From a plain decimal number such as "-1284.57", "12.5" or 12. It must not
     * have more digits after the point than the currency has: nothing is
     * rounded. For what a person types ("$1,284.57", "(12.50)"), use
     * AmountParser.
     *
     * @throws AmountException it is not a number, has too many digits after the point, or is too large
     */
    public static function of(BigDecimal|string|int $amount, ?Currency $currency = null): self
    {
        $currency ??= Currency::current();

        try {
            $decimal = $amount instanceof BigDecimal ? $amount : BigDecimal::of(is_string($amount) ? trim($amount) : $amount);
        } catch (MathException $e) {
            throw new AmountException("\"{$amount}\" is not an amount.", 0, $e);
        }

        try {
            $scaled = $decimal->toScale($currency->digits, RoundingMode::Unnecessary);
        } catch (MathException $e) {
            throw new AmountException(sprintf(
                '"%s" has more than %d %s after the decimal point.',
                (string) $amount,
                $currency->digits,
                $currency->digits === 1 ? 'digit' : 'digits',
            ), 0, $e);
        }

        self::requireFits($scaled->getUnscaledValue());

        return new self($scaled, $currency);
    }

    /**
     * Add up a list of amounts, all in one currency. An empty list is zero in
     * the given currency (the install's when none is named).
     *
     * @param  iterable<self>  $amounts
     *
     * @throws AmountException the amounts are in different currencies
     */
    public static function sum(iterable $amounts, ?Currency $currency = null): self
    {
        $total = null;

        foreach ($amounts as $amount) {
            $total = $total === null ? $amount : $total->plus($amount);
        }

        return $total ?? self::zero($currency);
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    /**
     * The whole number of the smallest unit: what the database stores.
     *
     * @throws AmountException it does not fit in 64 bits (only a sum can grow that large)
     */
    public function minor(): int
    {
        try {
            return $this->value->getUnscaledValue()->toInt();
        } catch (MathException $e) {
            throw new AmountException('The amount '.$this->toPlainString().' is too large to store.', 0, $e);
        }
    }

    /** The whole number of the smallest unit as a BigInteger, which never overflows. */
    public function minorBig(): BigInteger
    {
        return $this->value->getUnscaledValue();
    }

    public function decimal(): BigDecimal
    {
        return $this->value;
    }

    /** @throws AmountException the other amount is in another currency */
    public function plus(self $other): self
    {
        $this->requireSameCurrency($other);

        return new self($this->value->plus($other->value), $this->currency);
    }

    /** @throws AmountException the other amount is in another currency */
    public function minus(self $other): self
    {
        $this->requireSameCurrency($other);

        return new self($this->value->minus($other->value), $this->currency);
    }

    public function negated(): self
    {
        return new self($this->value->negated(), $this->currency);
    }

    public function abs(): self
    {
        return new self($this->value->abs(), $this->currency);
    }

    public function isZero(): bool
    {
        return $this->value->isZero();
    }

    public function isNegative(): bool
    {
        return $this->value->isNegative();
    }

    public function isPositive(): bool
    {
        return $this->value->isPositive();
    }

    /** The same amount in the same currency. */
    public function equals(self $other): bool
    {
        return $this->currency->equals($other->currency) && $this->value->isEqualTo($other->value);
    }

    /** @throws AmountException the other amount is in another currency */
    public function compareTo(self $other): int
    {
        $this->requireSameCurrency($other);

        return $this->value->compareTo($other->value);
    }

    /**
     * Split this amount into shares in proportion to the weights, each a whole
     * number of the smallest unit, that add up to exactly this amount.
     *
     * The written rule: each share is first its exact part rounded down; the
     * units left over go one each to the shares with the largest remainders,
     * and between equal remainders to the earlier share. A minus amount is
     * split as its size and each share made minus. A weight of zero gets
     * nothing.
     *
     * @param  list<int|string|BigInteger>  $weights  whole numbers, none below zero, not all zero
     * @return list<self> one share per weight, in the same order
     *
     * @throws AmountException the weights cannot be used
     */
    public function allocate(array $weights): array
    {
        if ($weights === []) {
            throw new AmountException('There is nothing to split the amount between.');
        }

        $parts = [];

        foreach (array_values($weights) as $weight) {
            try {
                $part = $weight instanceof BigInteger ? $weight : BigInteger::of($weight);
            } catch (MathException $e) {
                throw new AmountException("\"{$weight}\" is not a whole number to split by.", 0, $e);
            }

            if ($part->isNegative()) {
                throw new AmountException('An amount cannot be split by a weight below zero.');
            }

            $parts[] = $part;
        }

        $whole = BigInteger::sum(...$parts);

        if ($whole->isZero()) {
            throw new AmountException('An amount cannot be split when every weight is zero.');
        }

        $total = $this->value->getUnscaledValue()->abs();
        $shares = [];
        $remainders = [];
        $given = BigInteger::zero();

        foreach ($parts as $index => $part) {
            [$share, $remainder] = $total->multipliedBy($part)->quotientAndRemainder($whole);
            $shares[$index] = $share;
            $remainders[$index] = $remainder;
            $given = $given->plus($share);
        }

        $left = $total->minus($given)->toInt();

        // Largest remainder first; between equal remainders, the earlier share.
        $order = array_keys($parts);
        usort($order, static fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b);

        foreach (array_slice($order, 0, $left) as $index) {
            $shares[$index] = $shares[$index]->plus(1);
        }

        $negative = $this->value->isNegative();

        return array_map(
            fn (BigInteger $share): self => self::ofMinor($negative ? $share->negated() : $share, $this->currency),
            $shares
        );
    }

    /** "-1284.57": a plain decimal, for history records and files. */
    public function toPlainString(): string
    {
        return (string) $this->value;
    }

    /** "1,284.57": the size of the amount with thousands separators, no sign and no symbol. */
    public function plain(): string
    {
        $text = (string) $this->value->abs();
        [$whole, $fraction] = str_contains($text, '.') ? explode('.', $text, 2) : [$text, ''];
        $whole = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }

    /** "$1,234.56" or "−$1,234.56". */
    public function format(): string
    {
        return ($this->isNegative() ? self::MINUS : '').$this->currency->symbol.$this->plain();
    }

    /** "+$3,184.22", "−$86.43" or "$0.00": an amount with its direction. */
    public function formatSigned(): string
    {
        $sign = $this->isNegative() ? self::MINUS : ($this->isPositive() ? '+' : '');

        return $sign.$this->currency->symbol.$this->plain();
    }

    /** "$500.00" whatever the sign: an amount whose side is shown some other way (a Debit or Credit column). */
    public function formatUnsigned(): string
    {
        return $this->currency->symbol.$this->plain();
    }

    /** "($1,234.56)" for a minus amount and "$1,234.56" otherwise, as a statement shows a balance on its other side. */
    public function formatBracketed(): string
    {
        return $this->isNegative() ? '('.$this->formatUnsigned().')' : $this->formatUnsigned();
    }

    public function jsonSerialize(): string
    {
        return $this->toPlainString();
    }

    public function __toString(): string
    {
        return $this->toPlainString();
    }

    /** @throws AmountException */
    private function requireSameCurrency(self $other): void
    {
        if (! $this->currency->equals($other->currency)) {
            throw new AmountException("An amount in {$this->currency->code} and one in {$other->currency->code} cannot be added or compared.");
        }
    }

    /** @throws AmountException */
    private static function requireFits(BigInteger $minor): void
    {
        if ($minor->isGreaterThan(self::MAX_MINOR) || $minor->isLessThan(self::MIN_MINOR)) {
            throw new AmountException('The amount is too large to store.');
        }
    }
}
