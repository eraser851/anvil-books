<?php

namespace App\Invoicing;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * The written rules of an invoice's figures (the invoicing plan's section E),
 * the same for a draft's totals, the issue, the PDF and the tests. Exact:
 * quantities are text through brick/math, money is whole cents, and nothing
 * is ever a float.
 *
 *  - Line amount = quantity × unit price, rounded to a whole cent, half away
 *    from zero (2.25 × 86.67 = 195.0075, so 195.01).
 *  - Subtotal = the sum of line amounts.
 *  - Taxable amount = the sum of the taxable lines' amounts; for a tax-exempt
 *    customer it is zero and that sum is the exempt amount instead.
 *  - Tax = taxable amount × the rate (in millionths: 8% is 80,000), rounded
 *    once per invoice to a whole cent, half away from zero (37.35 × 8% =
 *    2.988, so 2.99).
 *  - Total = subtotal + tax.
 *
 * A line with no quantity or no unit price has no amount yet (a draft may be
 * incomplete); it adds nothing to the sums, and the figures say so.
 */
final class InvoiceArithmetic
{
    /** The largest line amount or total kept: $999,999,999,999.99. */
    public const MAX_AMOUNT_MINOR = 99999999999999;

    private const MILLION = 1000000;

    /** A line's amount in cents: quantity × unit price, rounded half away from zero. */
    public static function lineAmount(string $quantity, int $unitPriceMinor): BigInteger
    {
        return Quantity::decimal($quantity)
            ->multipliedBy($unitPriceMinor)
            ->toScale(0, RoundingMode::HalfUp)
            ->toBigInteger();
    }

    /** The tax on a taxable amount at a rate in millionths, rounded once, half away from zero. */
    public static function tax(BigInteger|int $taxableMinor, int $rateMillionths): BigInteger
    {
        return BigDecimal::of($taxableMinor)
            ->multipliedBy($rateMillionths)
            ->dividedBy(self::MILLION, 0, RoundingMode::HalfUp)
            ->toBigInteger();
    }

    /**
     * A credit note's tax (the invoicing plan's section D): its taxable amount
     * at the invoice's kept rate, rounded once, half away from zero, but never
     * more than the invoice's tax not yet credited; and when it takes the
     * invoice's whole taxable amount not yet credited (or more), exactly the
     * tax not yet credited, so a full credit returns the exact tax.
     *
     * @param  int  $taxableMinor  the credit note's taxable amount (zero for an exempt customer)
     * @param  int|null  $rateMillionths  the invoice's kept rate
     * @param  int  $taxableLeftMinor  the invoice's taxable amount less its other credit notes'
     * @param  int  $taxLeftMinor  the invoice's tax less its other credit notes'
     */
    public static function creditNoteTax(int $taxableMinor, ?int $rateMillionths, int $taxableLeftMinor, int $taxLeftMinor): int
    {
        if ($taxableMinor <= 0 || $rateMillionths === null) {
            return 0;
        }

        $taxLeft = max(0, $taxLeftMinor);

        if ($taxableMinor >= $taxableLeftMinor) {
            return $taxLeft;
        }

        return min(self::tax($taxableMinor, $rateMillionths)->toInt(), $taxLeft);
    }

    /** A rate in millionths as a person reads it: 80000 is "8", 82500 is "8.25", 88750 is "8.875". */
    public static function percent(int $rateMillionths): string
    {
        return (string) BigDecimal::of($rateMillionths)->dividedBy(10000, 4)->strippedOfTrailingZeros();
    }

    /** A stored quantity as a page shows it: "2.0000" is "2", "2.2500" is "2.25". */
    public static function quantityText(string $quantity): string
    {
        return (string) Quantity::decimal($quantity)->strippedOfTrailingZeros();
    }

    /**
     * Work out an invoice's figures.
     *
     * @param  list<array{quantity: string|null, unit_price_minor: int|null, taxable: bool, account_id: int|null}>  $lines
     * @param  bool  $exempt  the customer is tax-exempt
     * @param  int|null  $rateMillionths  the rate in force on the issue date, or null when none is
     */
    public static function figures(array $lines, bool $exempt, ?int $rateMillionths): InvoiceFigures
    {
        $amounts = [];
        $subtotal = BigInteger::zero();
        $taxableLines = BigInteger::zero();
        $byAccount = [];
        $complete = true;

        foreach (array_values($lines) as $index => $line) {
            if ($line['quantity'] === null || $line['unit_price_minor'] === null) {
                $amounts[$index] = null;
                $complete = false;

                continue;
            }

            $amount = self::lineAmount($line['quantity'], $line['unit_price_minor']);
            $amounts[$index] = $amount;
            $subtotal = $subtotal->plus($amount);

            if ($line['taxable']) {
                $taxableLines = $taxableLines->plus($amount);
            }

            if ($line['account_id'] !== null) {
                $byAccount[$line['account_id']] = ($byAccount[$line['account_id']] ?? BigInteger::zero())->plus($amount);
            }
        }

        $taxable = $exempt ? BigInteger::zero() : $taxableLines;
        $exemptAmount = $exempt ? $taxableLines : BigInteger::zero();
        $rateMissing = ! $exempt && $rateMillionths === null && ! $taxableLines->isZero();
        $tax = $rateMillionths === null || $taxable->isNegativeOrZero() ? BigInteger::zero() : self::tax($taxable, $rateMillionths);
        $total = $subtotal->plus($tax);

        $big = [...array_filter($amounts), $subtotal, $taxableLines, $tax, $total, ...array_values($byAccount)];
        $tooLarge = false;

        foreach ($big as $value) {
            if ($value->abs()->isGreaterThan(self::MAX_AMOUNT_MINOR)) {
                $tooLarge = true;
            }
        }

        $int = static fn (BigInteger $value): int => $tooLarge ? 0 : $value->toInt();

        return new InvoiceFigures(
            lineAmounts: array_map(static fn (?BigInteger $amount): ?int => $amount === null ? null : $int($amount), $amounts),
            subtotalMinor: $int($subtotal),
            taxableMinor: $int($taxable),
            exemptMinor: $int($exemptAmount),
            nonTaxableMinor: $int($subtotal->minus($taxableLines)),
            taxableLinesMinor: $int($taxableLines),
            taxMinor: $int($tax),
            totalMinor: $int($total),
            byAccount: array_map($int, $byAccount),
            rateMillionths: $rateMillionths,
            complete: $complete,
            rateMissing: $rateMissing,
            tooLarge: $tooLarge,
        );
    }
}
